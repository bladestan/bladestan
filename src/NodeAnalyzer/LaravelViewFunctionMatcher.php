<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\ValueObject\RenderTemplateWithParameters;
use Illuminate\Support\Facades\Response as ResponseFacades;
use Illuminate\Support\Facades\View;
use Illuminate\View\Component;
use Livewire\Component as LivewireComponent;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;

final class LaravelViewFunctionMatcher
{
    public function __construct(
        private readonly ViewDataParametersAnalyzer $viewDataParametersAnalyzer,
        private readonly MagicViewWithCallParameterResolver $magicViewWithCallParameterResolver,
        private readonly ClassPropertiesResolver $classPropertiesResolver,
        private readonly ViewNameResolver $viewNameResolver,
    ) {
    }

    /**
     * @return list<RenderTemplateWithParameters>
     */
    public function match(FuncCall|StaticCall $callLike, Scope $scope): array
    {
        // view('', []);
        if ($callLike instanceof FuncCall
            && $callLike->name instanceof Name
            && $scope->resolveName($callLike->name) === 'view'
        ) {
            return $this->matchView($callLike, $scope);
        }

        if (! $callLike instanceof StaticCall || ! $callLike->name instanceof Identifier) {
            return [];
        }

        // View::make('', []);
        if ($callLike->name->name === 'make' && CallArguments::isStaticCallOn($callLike, View::class, $scope)) {
            return $this->matchView($callLike, $scope);
        }

        // ResponseFacades::view('', []);
        if ($callLike->name->name === 'view'
            && CallArguments::isStaticCallOn($callLike, ResponseFacades::class, $scope)
        ) {
            return $this->matchResponse($callLike, $scope);
        }

        return [];
    }

    /**
     * A `with*` method called on the response is not about the view.
     *
     * @return list<RenderTemplateWithParameters>
     */
    private function matchResponse(StaticCall $staticCall, Scope $scope): array
    {
        $resolvedParameters = $this->viewDataParametersAnalyzer->resolveArgument($staticCall, 1, 'data', $scope);

        $templates = [];
        foreach ($this->viewNameResolver->resolveArgument($staticCall, 0, 'view', $scope) as $viewName) {
            $templates[] = RenderTemplateWithParameters::fromResolved($viewName, $resolvedParameters);
        }

        return $templates;
    }

    /**
     * @return list<RenderTemplateWithParameters>
     */
    private function matchView(FuncCall|StaticCall $callLike, Scope $scope): array
    {
        $viewNames = $this->viewNameResolver->resolveArgument($callLike, 0, 'view', $scope);
        if ($viewNames === []) {
            return [];
        }

        $data = $this->magicViewWithCallParameterResolver->resolve($callLike, $scope)
            ->withFallback($this->viewDataParametersAnalyzer->resolveFactoryData($callLike, 1, $scope));

        // Other classes, such as controllers, pass nothing of their own.
        if ($scope->isInClass()) {
            $classReflection = $scope->getClassReflection();
            if ($classReflection->is(Component::class) || $classReflection->is(LivewireComponent::class)) {
                $data = $data->withFallback(
                    $this->classPropertiesResolver->resolveForComponentView($callLike, $classReflection, $scope),
                );
            }
        }

        $forwardsScope = $this->viewDataParametersAnalyzer->forwardsScope($callLike, 1);

        $templates = [];
        foreach ($viewNames as $viewName) {
            $templates[] = RenderTemplateWithParameters::fromResolved($viewName, $data, forwardsScope: $forwardsScope);
        }

        return $templates;
    }
}
