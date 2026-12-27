<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\ValueObject\RenderTemplateWithParameters;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Type\ObjectType;

/**
 * Matches `Route::view('/uri', 'view', $data)`.
 */
final class RouteViewMatcher
{
    public function __construct(
        private readonly ViewDataParametersAnalyzer $viewDataParametersAnalyzer,
        private readonly ViewNameResolver $viewNameResolver,
    ) {
    }

    /**
     * @return list<RenderTemplateWithParameters>
     */
    public function match(MethodCall|StaticCall $call, Scope $scope): array
    {
        if (! $call->name instanceof Identifier || $call->name->name !== 'view' || ! $this->isRouter($call, $scope)) {
            return [];
        }

        $resolvedParameters = $this->viewDataParametersAnalyzer->resolveArgument($call, 2, 'data', $scope);
        $routeParameters = $this->routeParameters($call, $scope);

        $templates = [];
        foreach ($this->viewNameResolver->resolveArgument($call, 1, 'view', $scope) as $viewName) {
            $templates[] = RenderTemplateWithParameters::fromResolved(
                $viewName,
                $resolvedParameters,
                routeParameters: $routeParameters,
            );
        }

        return $templates;
    }

    /**
     * The required parameters in the URI, which reach the view as well.
     *
     * @return list<string>
     */
    private function routeParameters(MethodCall|StaticCall $call, Scope $scope): array
    {
        $uri = CallArguments::find($call, 0, 'uri');
        $uris = $uri instanceof Arg ? $scope->getType($uri->value)
            ->getConstantStrings() : [];
        if (count($uris) !== 1) {
            return [];
        }

        preg_match_all('/\{(\w+)(?::\w+)?\}/', $uris[0]->getValue(), $matches);

        return $matches[1];
    }

    private function isRouter(MethodCall|StaticCall $call, Scope $scope): bool
    {
        if ($call instanceof StaticCall) {
            return CallArguments::isStaticCallOn($call, Route::class, $scope);
        }

        return (new ObjectType(Router::class))->isSuperTypeOf($scope->getType($call->var))
            ->yes();
    }
}
