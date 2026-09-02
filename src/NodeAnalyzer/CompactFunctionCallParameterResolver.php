<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\ValueObject\ResolvedParameters;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Type;

final class CompactFunctionCallParameterResolver
{
    /**
     * Resolve a compact() call to a variable-name-to-type map. An argument
     * whose names are not all known makes it unresolved.
     */
    public function resolveParameters(FuncCall $compactFuncCall, Scope $scope): ResolvedParameters
    {
        if ($compactFuncCall->isFirstClassCallable()) {
            return new ResolvedParameters([], false);
        }

        $resolvedParameters = new ResolvedParameters([]);
        foreach ($compactFuncCall->getArgs() as $funcArg) {
            $resolvedParameters = $resolvedParameters->withFallback(
                $funcArg->unpack
                    ? new ResolvedParameters([], false)
                    : $this->resolveNames($scope->getType($funcArg->value), $scope),
            );
        }

        return $resolvedParameters;
    }

    /**
     * compact() also takes arrays of names, nested to any depth.
     */
    private function resolveNames(Type $type, Scope $scope): ResolvedParameters
    {
        $alternatives = [];
        foreach ($type->getConstantStrings() as $constantStringType) {
            $name = $constantStringType->getValue();
            $alternatives[] = new ResolvedParameters([
                $name => $scope->getType(new Variable($name)),
            ]);
        }

        foreach ($type->getConstantArrays() as $constantArrayType) {
            $optionalKeys = $constantArrayType->getOptionalKeys();
            $alternative = new ResolvedParameters([]);
            foreach ($constantArrayType->getValueTypes() as $index => $valueType) {
                $nested = $this->resolveNames($valueType, $scope);
                $alternative = $alternative->withFallback(
                    in_array($index, $optionalKeys, true) ? $nested->asConditional() : $nested,
                );
            }

            $alternatives[] = $alternative;
        }

        return ResolvedParameters::fromAlternatives($alternatives);
    }
}
