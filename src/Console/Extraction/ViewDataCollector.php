<?php

declare(strict_types=1);

namespace Bladestan\Console\Extraction;

use Bladestan\Compiler\TypeStringValidator;
use Bladestan\NodeAnalyzer\BladeScopeVariables;
use Bladestan\NodeAnalyzer\RenderSiteMatcher;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

/**
 * Collects the types passed at each render site, for
 * `bladestan:generate-signatures`. A site that forwards its scope (a compiled
 * `@include`) also records the whole scope under `forwarded`.
 *
 * @implements Collector<CallLike, list<array{view: string, variables: array<string, string>, forwarded: array<string, string>, line: int}>>
 * @see \Bladestan\Tests\Console\Extraction\ViewSignatureCollectedDataRuleTest
 */
final class ViewDataCollector implements Collector
{
    public function __construct(
        private readonly RenderSiteMatcher $renderSiteMatcher,
        private readonly TypeStringValidator $typeStringValidator,
    ) {
    }

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    /**
     * @param CallLike $node
     * @return list<array{view: string, variables: array<string, string>, forwarded: array<string, string>, line: int}>|null
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        $sites = [];
        foreach ($this->renderSiteMatcher->match($node, $scope) as $renderTemplateWithParameter) {
            // A component's signature is scaffolded from its @props, because the
            // props a tag leaves out would be typed as nullable here.
            if ($renderTemplateWithParameter->templateName === null || $renderTemplateWithParameter->isComponent) {
                continue;
            }

            $variables = [];
            foreach ($renderTemplateWithParameter->parametersArray as $variableName => $type) {
                // The template already gets these without a signature.
                if (BladeScopeVariables::isInternal($variableName)
                    || in_array($variableName, $renderTemplateWithParameter->suppliedVariables, true)
                ) {
                    continue;
                }

                if (in_array($variableName, $renderTemplateWithParameter->conditionalVariables, true)) {
                    $type = TypeCombinator::addNull($type);
                }

                $variables[$variableName] = $this->describeType($type);
            }

            $sites[] = [
                'view' => $renderTemplateWithParameter->templateName,
                'variables' => $variables,
                'forwarded' => $renderTemplateWithParameter->forwardsScope ? $this->forwardedScope($scope) : [],
                'line' => $node->getStartLine(),
            ];
        }

        return $sites === [] ? null : $sites;
    }

    /**
     * The types of every scope variable an `@include` forwards. Which of them
     * the partial needs is up to {@see TemplateFreeVariableCollector}.
     *
     * @return array<string, string>
     */
    private function forwardedScope(Scope $scope): array
    {
        $forwarded = [];
        foreach ($scope->getDefinedVariables() as $variableName) {
            if (BladeScopeVariables::isInternal($variableName)) {
                continue;
            }

            $forwarded[$variableName] = $this->describeType($scope->getVariableType($variableName));
        }

        return $forwarded;
    }

    /**
     * Literals are generalized, so passing `'Hello'` gives `string`.
     */
    private function describeType(Type $type): string
    {
        return $this->typeStringValidator->describe($type->generalize(GeneralizePrecision::lessSpecific()));
    }
}
