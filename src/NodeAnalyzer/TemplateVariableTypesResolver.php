<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\ValueObject\ResolvedParameters;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PHPStan\Analyser\Scope;

final class TemplateVariableTypesResolver
{
    public function __construct(
        private readonly ViewVariableAnalyzer $viewVariableAnalyzer,
    ) {
    }

    /**
     * Resolve an array literal to a variable-name-to-type map. A key or a
     * spread array that is not known makes it unresolved.
     */
    public function resolveArray(Array_ $array, Scope $scope): ResolvedParameters
    {
        $resolvedParameters = new ResolvedParameters([]);
        foreach ($array->items as $arrayItem) {
            // A later item replaces an earlier one with the same key.
            $resolvedParameters = $resolvedParameters->withOverrides($this->resolveItem($arrayItem, $scope));
        }

        return $resolvedParameters;
    }

    private function resolveItem(ArrayItem $arrayItem, Scope $scope): ResolvedParameters
    {
        if ($arrayItem->unpack) {
            return $this->viewVariableAnalyzer->resolve($arrayItem->value, $scope);
        }

        // An integer key cannot be a variable.
        if (! $arrayItem->key instanceof Expr || $scope->getType($arrayItem->key)->isInteger()->yes()) {
            return new ResolvedParameters([]);
        }

        $names = [];
        foreach ($scope->getType($arrayItem->key)->getConstantStrings() as $constantStringType) {
            $names[] = $constantStringType->getValue();
        }

        return ResolvedParameters::oneOf($names, $scope->getType($arrayItem->value));
    }
}
