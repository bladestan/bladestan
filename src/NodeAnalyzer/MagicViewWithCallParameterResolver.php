<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\PhpParser\NodeVisitor\ViewFunctionArgumentsNodeVisitor;
use Bladestan\ValueObject\BranchArm;
use Bladestan\ValueObject\ResolvedParameters;
use Bladestan\ValueObject\ViewReturn;
use Bladestan\ValueObject\ViewWithCall;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Type\TypeCombinator;

final class MagicViewWithCallParameterResolver
{
    public function __construct(
        private readonly ViewDataParametersAnalyzer $viewDataParametersAnalyzer,
    ) {
    }

    /**
     * Resolve the data passed through `->with(...)`, as recorded by
     * ViewFunctionArgumentsNodeVisitor.
     */
    public function resolve(CallLike $callLike, Scope $scope): ResolvedParameters
    {
        /** @var list<ViewWithCall> $viewWithCalls */
        $viewWithCalls = $callLike->getAttribute('viewWithCalls', []);
        /** @var list<ViewReturn> $viewReturns */
        $viewReturns = $callLike->getAttribute(ViewFunctionArgumentsNodeVisitor::RETURNS_ATTRIBUTE, []);
        $resolved = $callLike->getAttribute('viewWithUnresolved', false) !== true;

        // Every place that returns the view has to have been given the data.
        $alternatives = [];
        foreach ($viewReturns as $viewReturn) {
            $alternatives[] = $this->resolveCalls(
                array_slice($viewWithCalls, 0, $viewReturn->precedingWithCalls),
                $viewReturn->path,
                $resolved,
                $scope,
            );
        }

        return $alternatives === []
            ? $this->resolveCalls($viewWithCalls, [], $resolved, $scope)
            : ResolvedParameters::fromAlternatives($alternatives);
    }

    /**
     * @param list<ViewWithCall> $viewWithCalls
     * @param list<BranchArm> $returnPath
     */
    private function resolveCalls(
        array $viewWithCalls,
        array $returnPath,
        bool $resolved,
        Scope $scope,
    ): ResolvedParameters {
        $parameters = [];
        $paths = [];
        foreach ($viewWithCalls as $viewWithCall) {
            $path = $this->pathWithin($viewWithCall->path, $returnPath);
            if ($path === null) {
                continue;
            }

            $data = $this->resolveCall($viewWithCall, $scope);
            $resolved = $resolved && $data->resolved;

            foreach ($data->parameters as $name => $type) {
                $paths[$name] ??= [];
                if (in_array($name, $data->conditional, true)) {
                    $parameters[$name] = isset($parameters[$name])
                        ? TypeCombinator::union($parameters[$name], $type)
                        : $type;
                    continue;
                }

                $parameters[$name] = $type;
                $paths[$name][] = $path;
            }
        }

        $conditional = [];
        foreach ($paths as $name => $pathsToName) {
            if (! $this->isAlwaysReached($pathsToName)) {
                $conditional[] = (string) $name;
            }
        }

        return new ResolvedParameters($parameters, $resolved, $conditional);
    }

    /**
     * What is left of a path for code that is itself in a branch, or null when
     * the two are in different arms.
     *
     * @param list<BranchArm> $path
     * @param list<BranchArm> $outerPath
     * @return list<BranchArm>|null
     */
    private function pathWithin(array $path, array $outerPath): ?array
    {
        $shared = 0;
        while (isset($path[$shared], $outerPath[$shared]) && $path[$shared]->branch === $outerPath[$shared]->branch) {
            if (! $path[$shared]->isSameAs($outerPath[$shared])) {
                return null;
            }

            ++$shared;
        }

        return array_slice($path, $shared);
    }

    private function resolveCall(ViewWithCall $viewWithCall, Scope $scope): ResolvedParameters
    {
        // The scope is that of the view-creating call. In a later statement a
        // variable may hold something else, so only literals can be trusted.
        if (! $viewWithCall->isChained && ! $this->hasLiteralKeys($viewWithCall)) {
            return new ResolvedParameters([], false);
        }

        if (! $viewWithCall->key instanceof Expr) {
            return $this->viewDataParametersAnalyzer->resolveExpression($viewWithCall->value, $scope);
        }

        $names = [];
        foreach ($scope->getType($viewWithCall->key)->getConstantStrings() as $constantStringType) {
            $names[] = $constantStringType->getValue();
        }

        return ResolvedParameters::oneOf($names, $scope->getType($viewWithCall->value));
    }

    private function hasLiteralKeys(ViewWithCall $viewWithCall): bool
    {
        if ($viewWithCall->key instanceof Expr) {
            return $viewWithCall->key instanceof String_;
        }

        if ($viewWithCall->value instanceof FuncCall) {
            return $this->isCompactOfLiterals($viewWithCall->value);
        }

        if (! $viewWithCall->value instanceof Array_) {
            return false;
        }

        foreach ($viewWithCall->value->items as $item) {
            if (! $item->key instanceof String_) {
                return false;
            }
        }

        return true;
    }

    private function isCompactOfLiterals(FuncCall $funcCall): bool
    {
        if (! $funcCall->name instanceof Name
            || $funcCall->name->getLast() !== 'compact'
            || $funcCall->isFirstClassCallable()
        ) {
            return false;
        }

        foreach ($funcCall->getArgs() as $arg) {
            if ($arg->unpack || ! $arg->value instanceof String_) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every way through the code takes at least one of the paths.
     *
     * @param list<list<BranchArm>> $paths
     */
    private function isAlwaysReached(array $paths): bool
    {
        $branches = [];
        $pathsByArm = [];
        foreach ($paths as $path) {
            if ($path === []) {
                return true;
            }

            $branchId = spl_object_id($path[0]->branch);
            $branches[$branchId] = $path[0]->branch;
            $pathsByArm[$branchId][$path[0]->arm][] = array_slice($path, 1);
        }

        foreach ($branches as $branchId => $branch) {
            if (! $branch->exhaustive) {
                continue;
            }

            foreach ($branch->continuingArms as $arm) {
                if (! $this->isAlwaysReached($pathsByArm[$branchId][$arm] ?? [])) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }
}
