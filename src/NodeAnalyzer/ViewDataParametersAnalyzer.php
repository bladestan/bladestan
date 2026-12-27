<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\ValueObject\ResolvedParameters;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;

final class ViewDataParametersAnalyzer
{
    public function __construct(
        private readonly CompactFunctionCallParameterResolver $compactFunctionCallParameterResolver,
        private readonly ViewVariableAnalyzer $viewVariableAnalyzer,
        private readonly TemplateVariableTypesResolver $templateVariableTypesResolver,
    ) {
    }

    /**
     * Resolve the `$data` and `$mergeData` of a view factory method, which
     * follow each other. The scope passed with get_defined_vars() is left to
     * {@see self::forwardsScope()}.
     */
    public function resolveFactoryData(CallLike $callLike, int $dataPosition, Scope $scope): ResolvedParameters
    {
        $resolvedParameters = new ResolvedParameters([]);
        foreach (['data', 'mergeData'] as $offset => $name) {
            if ($this->isDefinedVars(CallArguments::find($callLike, $dataPosition + $offset, $name))) {
                continue;
            }

            $resolvedParameters = $resolvedParameters->withFallback(
                $this->resolveArgument($callLike, $dataPosition + $offset, $name, $scope),
            );
        }

        return $resolvedParameters;
    }

    /**
     * Whether the surrounding scope is passed on, as a compiled `@include` does.
     */
    public function forwardsScope(CallLike $callLike, int $dataPosition): bool
    {
        return $this->isDefinedVars(CallArguments::find($callLike, $dataPosition, 'data'))
            || $this->isDefinedVars(CallArguments::find($callLike, $dataPosition + 1, 'mergeData'));
    }

    /**
     * Resolve the view data a call takes as one of its arguments.
     */
    public function resolveArgument(CallLike $callLike, int $position, string $name, Scope $scope): ResolvedParameters
    {
        $arg = CallArguments::find($callLike, $position, $name);
        if (! $arg instanceof Arg) {
            // A spread may still supply it.
            return new ResolvedParameters([], ! CallArguments::hasSpread($callLike));
        }

        return $this->resolveExpression($arg->value, $scope);
    }

    public function resolveExpression(Expr $expr, Scope $scope): ResolvedParameters
    {
        if ($expr instanceof Array_) {
            return $this->templateVariableTypesResolver->resolveArray($expr, $scope);
        }

        if ($expr instanceof FuncCall
            && $expr->name instanceof Name
            && $scope->resolveName($expr->name) === 'compact'
        ) {
            return $this->compactFunctionCallParameterResolver->resolveParameters($expr, $scope);
        }

        return $this->viewVariableAnalyzer->resolve($expr, $scope);
    }

    private function isDefinedVars(?Arg $arg): bool
    {
        return $arg?->value instanceof FuncCall
            && $arg->value->name instanceof Name
            && $arg->value->name->toLowerString() === 'get_defined_vars';
    }
}
