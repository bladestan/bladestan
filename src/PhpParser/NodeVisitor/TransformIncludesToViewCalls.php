<?php

declare(strict_types=1);

namespace Bladestan\PhpParser\NodeVisitor;

use Illuminate\Support\Arr;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\NodeVisitorAbstract;

/**
 * Rewrites compiled `@include` directives to `view()` calls, so that
 * ViewCallSiteRule validates them like any other:
 *
 *     echo $__env->make('header', ['a' => 1], array_diff_key(get_defined_vars(), ...))->render();
 *     view('header', ['a' => 1], get_defined_vars());
 *
 * The third argument marks that the surrounding scope is forwarded. `@each`
 * does not forward it.
 *
 * Must run in a separate traversal after TransformEach and TransformIncludes,
 * which produce the statements matched here.
 */
final class TransformIncludesToViewCalls extends NodeVisitorAbstract
{
    public function enterNode(Node $node): ?Expression
    {
        if (! $node instanceof Echo_) {
            return null;
        }

        $expr = $node->exprs[0];
        if (! $expr instanceof MethodCall
            || ! $expr->name instanceof Identifier
            || $expr->name->name !== 'render'
        ) {
            return null;
        }

        $make = $expr->var;
        if (! $make instanceof MethodCall) {
            return null;
        }

        if (! $make->var instanceof Variable
            || $make->var->name !== '__env'
            || ! $make->name instanceof Identifier
            || ! in_array($make->name->name, ['make', 'first'], true)
        ) {
            return null;
        }

        $viewArg = $make->args[0] ?? null;
        if (! $viewArg instanceof Arg) {
            return null;
        }

        $explicitData = null;
        $forwardsScope = false;
        foreach (array_slice($make->args, 1) as $arg) {
            if (! $arg instanceof Arg) {
                continue;
            }

            if ($this->isScopeForwardingArg($arg->value)) {
                $forwardsScope = true;
            } elseif (! $explicitData instanceof Arg) {
                $explicitData = $arg;
            }
        }

        $args = [$viewArg, $explicitData ?? new Arg(new Array_([]))];
        if ($forwardsScope) {
            $args[] = new Arg(new FuncCall(new Name('get_defined_vars')));
        }

        // Which candidate is rendered depends on the ones that exist.
        $expression = new Expression(
            $make->name->name === 'first'
                ? new MethodCall($make->var, 'first', $args)
                : new FuncCall(new Name('view'), $args)
        );
        $expression->setAttributes($node->getAttributes());

        return $expression;
    }

    /**
     * Matches the forms Blade generates: `array_diff_key(get_defined_vars(),
     * ...)` for includes and `Arr::except(get_defined_vars(), ...)` for
     * extends. The same functions called on anything else are the author's own
     * data.
     */
    private function isScopeForwardingArg(Expr $expr): bool
    {
        if ($expr instanceof FuncCall && $expr->name instanceof Name) {
            return $expr->name->toLowerString() === 'array_diff_key'
                && $this->forwardsDefinedVars($expr);
        }

        if ($expr instanceof StaticCall && $expr->class instanceof FullyQualified) {
            return $expr->class->toString() === Arr::class
                && $expr->name instanceof Identifier
                && $expr->name->name === 'except'
                && $this->forwardsDefinedVars($expr);
        }

        return false;
    }

    private function forwardsDefinedVars(FuncCall|StaticCall $call): bool
    {
        $first = $call->args[0] ?? null;
        if (! $first instanceof Arg) {
            return false;
        }

        return $first->value instanceof FuncCall
            && $first->value->name instanceof Name
            && $first->value->name->toLowerString() === 'get_defined_vars';
    }
}
