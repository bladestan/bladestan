<?php

declare(strict_types=1);

namespace Bladestan\Rules;

use Bladestan\Compiler\PropsResolver;
use Bladestan\Compiler\SignatureMerger;
use Bladestan\Compiler\TypeStringValidator;
use Bladestan\NodeAnalyzer\BladeScopeVariables;
use Bladestan\NodeAnalyzer\RenderSiteMatcher;
use Bladestan\NodeAnalyzer\TemplateFilePathResolver;
use Bladestan\ValueObject\RenderTemplateWithParameters;
use InvalidArgumentException;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;

/**
 * Validates the data passed to a template against its merged signature.
 *
 * @implements Rule<CallLike>
 * @see \Bladestan\Tests\Rules\ViewCallSiteRuleTest
 */
final class ViewCallSiteRule implements Rule
{
    private const UNRESOLVED_DATA_TIP = 'Pass the variables by name where the view is created, or type the data as an array shape, such as array{title: string}.';

    public function __construct(
        private readonly RenderSiteMatcher $renderSiteMatcher,
        private readonly TemplateFilePathResolver $templateFilePathResolver,
        private readonly SignatureMerger $signatureMerger,
        private readonly TypeStringValidator $typeStringValidator,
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

        try {
            $bladeFilePath = $this->templateFilePathResolver->resolveExistingFilePath($templateName);
        } catch (InvalidArgumentException $invalidArgumentException) {
            return [
                RuleErrorBuilder::message($invalidArgumentException->getMessage())
                    ->identifier('bladestan.templateNotFound')
                    ->build(),
            ];
        }

        // Validate against the merged signature (the template's own, combined
        // with its @extends chain). A child that declares nothing of its own
        // still inherits its layout's contract: Blade forwards the child's
        // whole scope to the layout, so a call site missing a layout-required
        // variable is just as broken as one missing the child's own.
        $mergedSignature = $this->signatureMerger->mergeForTemplate($bladeFilePath);
        $templateSignature = $mergedSignature->signature;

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

            // Supplied by Blade itself.
            if (BladeScopeVariables::isInternal($varName)) {
                continue;
            }

            // A surrounding component may provide what is in @aware.
            if (in_array($varName, $propsWithDefault, true) || in_array($varName, $awareNames, true)) {
                continue;
            }

            // An @include also passes the surrounding scope. PHPStan considers
            // unknown variables at file level maybe-defined, so require
            // certainty.
            if ($renderTemplateWithParameters->forwardsScope && $scope->hasVariableType($varName)->yes()) {
                $scopeType = $scope->getVariableType($varName);
                $expectedType = $this->typeStringValidator->resolve($expectedTypeString);
                assert($expectedType instanceof Type);

                $accepts = $this->ruleLevelHelper->accepts($expectedType, $scopeType, $scope->isDeclareStrictTypes());
                if (! $accepts->result && $renderTemplateWithParameters->hasUnresolvedData) {
                    // The data may replace it with a type that is accepted.
                    $undetermined[] = '$' . $varName;
                } elseif (! $accepts->result) {
                    $errors[] = RuleErrorBuilder::message(
                        sprintf(
                            'Template %s expects parameter $%s of type %s, but %s given by the surrounding scope.',
                            $templateName,
                            $varName,
                            $expectedTypeString,
                            $scopeType->describe(VerbosityLevel::typeOnly()),
                        ),
                    )
                        ->identifier('bladestan.parameterType')
                        ->acceptsReasonsTip($accepts->reasons)
                        ->build();
                }

                continue;
            }

            if ($renderTemplateWithParameters->hasUnresolvedData) {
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
}
