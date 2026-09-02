<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\ValueObject\ResolvedParameters;
use Illuminate\Contracts\Support\Arrayable;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Type\ObjectType;

final class ViewVariableAnalyzer
{
    /**
     * Resolve any expression to a variable-name-to-type map through its PHPStan
     * type. Unresolved unless that is made up of constant arrays.
     */
    public function resolve(Expr $expr, Scope $scope): ResolvedParameters
    {
        $type = $scope->getType($expr);

        $objectType = new ObjectType(Arrayable::class);
        if ($objectType->isSuperTypeOf($type)->yes()) {
            $extendedMethodReflection = $type->getMethod('toArray', $scope);
            $type = ParametersAcceptorSelector::selectFromArgs(
                $scope,
                [],
                $extendedMethodReflection->getVariants()
            )->getReturnType();
        }

        $alternatives = [];
        foreach ($type->getConstantArrays() as $constantArrayType) {
            $optionalKeys = $constantArrayType->getOptionalKeys();
            $valueTypes = $constantArrayType->getValueTypes();

            $parameters = [];
            $conditional = [];
            foreach ($constantArrayType->getKeyTypes() as $index => $keyType) {
                $name = $keyType->getValue();
                if (! is_string($name)) {
                    continue;
                }

                $parameters[$name] = $valueTypes[$index];
                if (in_array($index, $optionalKeys, true)) {
                    $conditional[] = $name;
                }
            }

            $alternatives[] = new ResolvedParameters($parameters, true, $conditional);
        }

        return ResolvedParameters::fromAlternatives($alternatives);
    }
}
