<?php

declare(strict_types=1);

namespace Bladestan\Rules;

use Bladestan\Compiler\PropsResolver;
use Bladestan\Compiler\SignatureMerger;
use Bladestan\Compiler\TypeStringValidator;
use Bladestan\Compiler\ViewDataResolver;
use Bladestan\NodeAnalyzer\BladeScopeVariables;
use Bladestan\NodeAnalyzer\RenderSiteMatcher;
use Bladestan\NodeAnalyzer\TemplateFilePathResolver;
use Bladestan\PHPStan\BladeEnvironmentValueExtension;
use Bladestan\PHPStan\TemplateSignatureValueExtension;
use Bladestan\ValueObject\Loop;
use Bladestan\ValueObject\MergedSignature;
use Bladestan\ValueObject\RenderTemplateWithParameters;
use Illuminate\View\ViewName;
use InvalidArgumentException;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use stdClass;
use Throwable;

/**
 * Validates the data passed to a template against its merged signature.
 *
 * @implements Rule<CallLike>
 * @see \Bladestan\Tests\Rules\ViewCallSiteRuleTest
 */
final class ViewCallSiteRule implements Rule
{
    private const UNRESOLVED_DATA_TIP = 'Pass the variables by name where the view is created, or type the data as an array shape, such as array{title: string}.';

    /**
     * @var array<string, Type>|null
     */
    private ?array $sharedData = null;

    /**
     * @var array<string, array<string, Type>|null>
     */
    private array $composedData = [];

    public function __construct(
        private readonly RenderSiteMatcher $renderSiteMatcher,
        private readonly TemplateFilePathResolver $templateFilePathResolver,
        private readonly SignatureMerger $signatureMerger,
        private readonly TypeStringValidator $typeStringValidator,
        private readonly ViewDataResolver $viewDataResolver,
        private readonly RuleLevelHelper $ruleLevelHelper,
        private readonly PropsResolver $propsResolver,
        private readonly bool $reportUnresolvedData,
        private readonly bool $reportUnresolvedViewNames,
        private readonly bool $reportUnresolvedRouteParameters,
    ) {
    }

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    /**
     * @param Scope&DependencyTracker $scope
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $errors = [];
        foreach ($this->renderSiteMatcher->match($node, $scope) as $renderTemplateWithParameter) {
            $errors = [...$errors, ...$this->validateCallSite($renderTemplateWithParameter, $scope)];
        }

        return $errors;
    }

    /**
     * @param Scope&DependencyTracker $scope
     * @return list<IdentifierRuleError>
     */
    private function validateCallSite(
        RenderTemplateWithParameters $renderTemplateWithParameters,
        Scope $scope
    ): array {
        $templateName = $renderTemplateWithParameters->templateName;
        if ($templateName === null) {
            return $this->reportUnresolvedViewNames ? [
                RuleErrorBuilder::message('Cannot determine which view is rendered, so the data passed to it is not checked.')
                    ->identifier('bladestan.unresolvedViewName')
                    ->tip("Use a literal name, or a type that lists the possible names, such as 'a'|'b'.")
                    ->build(),
            ] : [];
        }

        // What the view name resolves to is decided by the view finder's
        // configuration, so a change there re-analyses this call site.
        $scope->trackValueDependency(BladeEnvironmentValueExtension::class, BladeEnvironmentValueExtension::FINDER);

        try {
            $bladeFilePath = $this->templateFilePathResolver->resolveExistingFilePath($templateName);
        } catch (InvalidArgumentException $invalidArgumentException) {
            // Creating any file the finder looked for makes the view exist.
            foreach ($this->templateFilePathResolver->candidateFilePathsBefore($templateName, null) as $candidate) {
                $scope->trackFileDependency($candidate);
            }

            return [
                RuleErrorBuilder::message($invalidArgumentException->getMessage())
                    ->identifier('bladestan.templateNotFound')
                    ->build(),
            ];
        }

        // Creating a file the finder tries first would shadow the one found.
        foreach ($this->templateFilePathResolver->candidateFilePathsBefore($templateName, $bladeFilePath) as $candidate) {
            $scope->trackFileDependency($candidate);
        }

        // Includes the layouts' signatures even when the template has none,
        // since Blade forwards its scope to the layout.
        $mergedSignature = $this->signatureMerger->mergeForTemplate($bladeFilePath);
        $templateSignature = $mergedSignature->signature;

        TemplateSignatureValueExtension::track($scope, $mergedSignature);

        $errors = [];

        // Merge errors are reported on the template, by
        // TemplateSignatureMergeRule.

        if ($templateSignature->isEmpty()) {
            return $errors;
        }

        // Report invalid types and leave them out of the checks below.
        $invalidTypes = [];
        foreach ($templateSignature->variables as $varName => $expectedTypeString) {
            if ($this->typeStringValidator->resolve($expectedTypeString) instanceof Type) {
                continue;
            }

            $invalidTypes[$varName] = true;
            $errors[] = RuleErrorBuilder::message(
                sprintf(
                    'Template %s declares $%s as %s, which is not a valid PHPDoc type.',
                    $templateName,
                    $varName,
                    $expectedTypeString,
                ),
            )
                ->identifier('bladestan.invalidSignatureType')
                ->build();
        }

        $providedParams = $renderTemplateWithParameters->parametersArray;
        $propsWithDefault = [];
        $awareNames = [];
        if ($renderTemplateWithParameters->isComponent) {
            $contents = (string) @file_get_contents($bladeFilePath);
            $propsWithDefault = $this->propsResolver->namesWithDefault($contents);
            $awareNames = $this->propsResolver->awareNames($contents);
        }

        foreach ($providedParams as $varName => $providedType) {
            $expectedTypeString = $templateSignature->variables[$varName] ?? null;
            if ($expectedTypeString === null) {
                // Extra variables are allowed.
                continue;
            }

            if (isset($invalidTypes[$varName])) {
                // Already reported as an invalid type — don't check against it.
                continue;
            }

            if (in_array($varName, $propsWithDefault, true)) {
                // Blade replaces null with the default.
                $providedType = TypeCombinator::removeNull($providedType);
            }

            $expectedType = $this->typeStringValidator->resolve($expectedTypeString);
            assert($expectedType instanceof Type);

            // Accept what PHPStan would accept for a function argument at the
            // configured level.
            $accepts = $this->ruleLevelHelper->accepts($expectedType, $providedType, $scope->isDeclareStrictTypes());
            if (! $accepts->result) {
                $errors[] = RuleErrorBuilder::message(
                    sprintf(
                        'Template %s expects parameter $%s of type %s, but %s given.',
                        $templateName,
                        $varName,
                        $expectedTypeString,
                        $providedType->describe(VerbosityLevel::typeOnly()),
                    ),
                )
                    ->identifier('bladestan.parameterType')
                    ->acceptsReasonsTip($accepts->reasons)
                    ->build();
            }
        }

        $undetermined = [];
        foreach ($templateSignature->variables as $varName => $expectedTypeString) {
            $isConditional = in_array($varName, $renderTemplateWithParameters->conditionalVariables, true);
            if (isset($providedParams[$varName]) && ! $isConditional) {
                continue;
            }

            if (isset($invalidTypes[$varName])) {
                continue;
            }

            // A surrounding component may provide what is in @aware.
            if (in_array($varName, $propsWithDefault, true) || in_array($varName, $awareNames, true)) {
                continue;
            }

            // Composers run last, so theirs replaces whatever else is passed.
            [$composedType, $composersFailed] = $this->composedType($mergedSignature, $templateName, $varName, $scope);
            $ambientType = $composedType;
            $ambientSource = 'a view composer';

            // An @include also passes the surrounding scope. PHPStan considers
            // unknown variables at file level maybe-defined, so require
            // certainty.
            if (! $ambientType instanceof Type
                && $renderTemplateWithParameters->forwardsScope
                && $scope->hasVariableType($varName)
                    ->yes()
            ) {
                $ambientType = $scope->getVariableType($varName);
                $ambientSource = 'the surrounding scope';
            }

            if (! $ambientType instanceof Type) {
                $scope->trackValueDependency(
                    BladeEnvironmentValueExtension::class,
                    BladeEnvironmentValueExtension::SHARED,
                );
                $ambientType = $this->sharedData()[$varName] ?? null;
                $ambientSource = 'the data shared with every view';
            }

            if ($ambientType instanceof Type) {
                $expectedType = $this->typeStringValidator->resolve($expectedTypeString);
                assert($expectedType instanceof Type);

                // Typed as a class of ours to describe its properties, but it
                // is a plain object at runtime.
                if ((new ObjectType(Loop::class))->isSuperTypeOf($ambientType)->yes()
                    && $expectedType->accepts(new ObjectType(stdClass::class), true)->yes()
                ) {
                    continue;
                }

                $accepts = $this->ruleLevelHelper->accepts($expectedType, $ambientType, $scope->isDeclareStrictTypes());
                if (! $accepts->result
                    && ! $composedType instanceof Type
                    && ($renderTemplateWithParameters->hasUnresolvedData || $composersFailed)
                ) {
                    // The data may replace it with a type that is accepted.
                    $undetermined[] = '$' . $varName;
                } elseif (! $accepts->result) {
                    $errors[] = RuleErrorBuilder::message(
                        sprintf(
                            'Template %s expects parameter $%s of type %s, but %s given by %s.',
                            $templateName,
                            $varName,
                            $expectedTypeString,
                            $ambientType->describe(VerbosityLevel::typeOnly()),
                            $ambientSource,
                        ),
                    )
                        ->identifier('bladestan.parameterType')
                        ->acceptsReasonsTip($accepts->reasons)
                        ->build();
                }

                continue;
            }

            if (BladeScopeVariables::isImplementationDetail($varName)) {
                continue;
            }

            if ($renderTemplateWithParameters->hasUnresolvedData || $composersFailed) {
                $undetermined[] = '$' . $varName;
                continue;
            }

            if ($renderTemplateWithParameters->routeParameters !== null) {
                // An enclosing route group can add parameters too.
                if ($this->reportUnresolvedRouteParameters
                    && ! in_array($varName, $renderTemplateWithParameters->routeParameters, true)
                ) {
                    $errors[] = RuleErrorBuilder::message(
                        sprintf(
                            'Template %s requires parameter $%s of type %s, but neither the data nor the URI of the route provides it.',
                            $templateName,
                            $varName,
                            $expectedTypeString,
                        ),
                    )
                        ->identifier('bladestan.unresolvedRouteParameter')
                        ->build();
                }

                continue;
            }

            $errors[] = RuleErrorBuilder::message(
                sprintf(
                    $isConditional
                        ? 'Template %s requires parameter $%s of type %s, but it is only provided conditionally.'
                        : 'Template %s requires parameter $%s of type %s, but it was not provided.',
                    $templateName,
                    $varName,
                    $expectedTypeString,
                ),
            )
                ->identifier('bladestan.missingParameter')
                ->build();
        }

        if ($undetermined !== [] && $this->reportUnresolvedData) {
            $errors[] = RuleErrorBuilder::message(
                sprintf(
                    'Template %s requires %s %s, but the data passed to it cannot be fully determined.',
                    $templateName,
                    count($undetermined) === 1 ? 'parameter' : 'parameters',
                    implode(', ', $undetermined),
                ),
            )
                ->identifier('bladestan.unresolvedData')
                ->tip(self::UNRESOLVED_DATA_TIP)
                ->build();
        }

        return $errors;
    }

    /**
     * What a view composer gives a variable. It has to reach the first template
     * in the `@extends` chain that declares it, since a layout does not pass
     * anything back to its child.
     *
     * @param Scope&DependencyTracker $scope
     * @return array{Type|null, bool} The type, and whether a composer that could have given one failed
     */
    private function composedType(
        MergedSignature $mergedSignature,
        string $templateName,
        string $varName,
        Scope $scope,
    ): array {
        $type = null;
        $failed = false;
        foreach ($mergedSignature->declarations as $declaration) {
            $viewName = ViewName::normalize($declaration['viewName'] ?? $templateName);
            $scope->trackValueDependency(
                BladeEnvironmentValueExtension::class,
                BladeEnvironmentValueExtension::composerKey($viewName),
            );

            $composed = $this->composedData($viewName);
            $failed = $failed || $composed === null;
            $type = $composed[$varName] ?? $type;

            if (in_array($varName, $declaration['variables'], true)) {
                break;
            }
        }

        return [$type, $failed];
    }

    /**
     * @return array<string, Type>|null Null when a composer fails, which is reported on the template
     */
    private function composedData(string $viewName): ?array
    {
        if (! array_key_exists($viewName, $this->composedData)) {
            try {
                $this->composedData[$viewName] = $this->viewDataResolver->composed($viewName);
            } catch (Throwable) {
                $this->composedData[$viewName] = null;
            }
        }

        return $this->composedData[$viewName];
    }

    /**
     * @return array<string, Type>
     */
    private function sharedData(): array
    {
        return $this->sharedData ??= $this->viewDataResolver->shared();
    }
}
