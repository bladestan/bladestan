<?php

declare(strict_types=1);

namespace Bladestan\Console\Extraction;

use Bladestan\NodeAnalyzer\BladeScopeVariables;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use function is_string;

/**
 * Records the variables a template reads without defining them: the inputs a
 * partial expects from the scope of whatever includes it.
 *
 * @implements Collector<Variable, array{source: string, name: string}>
 * @see \Bladestan\Tests\Console\Extraction\ViewSignatureCollectedDataRuleTest
 */
final class TemplateFreeVariableCollector implements Collector
{
    private const TEMPLATE_SUFFIX = '.blade.php';

    public function getNodeType(): string
    {
        return Variable::class;
    }

    /**
     * @param Variable $node
     * @return array{source: string, name: string}|null
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        $file = $scope->getFile();
        if (! str_ends_with($file, self::TEMPLATE_SUFFIX)) {
            return null;
        }

        if (! is_string($node->name) || BladeScopeVariables::isInternal($node->name)) {
            return null;
        }

        // Same conditions as PHPStan's DefinedVariableRule.
        if ($scope->isInExpressionAssign($node) || $scope->isUndefinedExpressionAllowed($node)) {
            return null;
        }

        if ($scope->hasVariableType($node->name)->yes()) {
            return null;
        }

        return [
            'source' => realpath($file) ?: $file,
            'name' => $node->name,
        ];
    }
}
