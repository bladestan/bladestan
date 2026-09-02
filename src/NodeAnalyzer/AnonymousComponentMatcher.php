<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\ValueObject\RenderTemplateWithParameters;
use Bladestan\ValueObject\ResolvedParameters;
use Illuminate\View\AnonymousComponent;
use Illuminate\View\ComponentAttributeBag;
use Illuminate\View\ComponentSlot;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;

/**
 * Matches the `new AnonymousComponent(view: 'components.alert', data: [...])`
 * that `<x-alert>` is compiled to.
 */
final class AnonymousComponentMatcher
{
    public function __construct(
        private readonly ViewDataParametersAnalyzer $viewDataParametersAnalyzer,
        private readonly ViewNameResolver $viewNameResolver,
    ) {
    }

    /**
     * @return list<RenderTemplateWithParameters>
     */
    public function match(New_ $new, Scope $scope): array
    {
        if (! $new->class instanceof Name || $new->class->toString() !== AnonymousComponent::class) {
            return [];
        }

        $passed = $this->viewDataParametersAnalyzer->resolveArgument($new, 1, 'data', $scope);

        // `{{ $attributes }}` on the tag passes on whatever is in the bag.
        $forwardsAttributes = isset($passed->parameters['attributes']);

        $supplied = [
            'slot' => new ObjectType(ComponentSlot::class),
            'attributes' => new ObjectType(ComponentAttributeBag::class),
            'componentName' => new StringType(),
        ];
        $resolvedParameters = (new ResolvedParameters($supplied, ! $forwardsAttributes))->withFallback($passed);

        $templates = [];
        foreach ($this->viewNameResolver->resolveArgument($new, 0, 'view', $scope) as $viewName) {
            // This namespace only exists while a mail is being rendered.
            if ($viewName !== null && str_starts_with($viewName, 'mail::')) {
                continue;
            }

            $templates[] = RenderTemplateWithParameters::fromResolved(
                $viewName,
                $resolvedParameters,
                array_keys($supplied),
                isComponent: true,
            );
        }

        return $templates;
    }
}
