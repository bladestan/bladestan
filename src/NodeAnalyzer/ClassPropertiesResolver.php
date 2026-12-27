<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\PhpParser\NodeVisitor\ViewFunctionArgumentsNodeVisitor;
use Bladestan\ValueObject\ResolvedParameters;
use Illuminate\Mail\Mailable;
use Illuminate\View\Component;
use Illuminate\View\ComponentSlot;
use Livewire\Component as LivewireComponent;
use PhpParser\Node\Expr\CallLike;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use ReflectionProperty;

final class ClassPropertiesResolver
{
    /**
     * The methods whose view Laravel or Livewire adds the properties to.
     */
    private const RENDERING_METHODS = ['render', 'resolveView', 'placeholder'];

    /**
     * What a component adds to a view created in it. Only the view it renders
     * as gets the properties, not one it renders itself along the way.
     */
    public function resolveForComponentView(
        CallLike $callLike,
        ClassReflection $classReflection,
        Scope $scope,
    ): ResolvedParameters {
        if ($callLike->getAttribute(ViewFunctionArgumentsNodeVisitor::RENDERED_ATTRIBUTE) === true) {
            return new ResolvedParameters([]);
        }

        $resolvedParameters = new ResolvedParameters($this->resolve($classReflection, $scope));
        if ($callLike->getAttribute(ViewFunctionArgumentsNodeVisitor::RETURNED_ATTRIBUTE) === true
            && in_array($scope->getFunctionName(), self::RENDERING_METHODS, true)
        ) {
            return $resolvedParameters;
        }

        // It may still end up as the component's view, such as through a helper method.
        return new ResolvedParameters(
            $resolvedParameters->parameters,
            false,
            array_keys($resolvedParameters->parameters),
        );
    }

    /**
     * @return array<string, Type>
     */
    public function resolve(ClassReflection $classReflection, Scope $scope): array
    {
        $reflectionClass = $classReflection->getNativeReflection();
        $result = [];

        foreach ($reflectionClass->getProperties(ReflectionProperty::IS_PUBLIC) as $reflectionProperty) {
            // Laravel passes a mailable's public properties to its view, except
            // the ones that configure the mail itself (Mailable::buildViewData()).
            if ($reflectionProperty->getDeclaringClass()->getName() === Mailable::class) {
                continue;
            }

            $propertyName = $reflectionProperty->getName();
            $result[$propertyName] = $classReflection->getProperty($propertyName, $scope)->getReadableType();
        }

        if ($reflectionClass->isSubclassOf(Component::class)) {
            $result += [
                'slot' => new ObjectType(ComponentSlot::class),
            ];
        } elseif ($reflectionClass->isSubclassOf(LivewireComponent::class)) {
            $objectType = new ObjectType($reflectionClass->getName());
            $result += [
                '__livewire' => $objectType,
                '_instance' => $objectType,
                'this' => $objectType,
            ];
        }

        return $result;
    }
}
