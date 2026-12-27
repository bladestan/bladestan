<?php

declare(strict_types=1);

namespace Bladestan\PhpParser\NodeVisitor;

use Bladestan\NodeAnalyzer\CallArguments;
use Bladestan\ValueObject\Branch;
use Bladestan\ValueObject\BranchArm;
use Bladestan\ValueObject\ViewReturn;
use Bladestan\ValueObject\ViewWithCall;
use Illuminate\Support\Str;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Exit_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Continue_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeVisitorAbstract;
use SplObjectStorage;

/**
 * Records the data passed through `->with(...)` on the call that created the
 * view, for {@see \Bladestan\NodeAnalyzer\MagicViewWithCallParameterResolver}:
 *
 * - `viewWithCalls`: a list of {@see ViewWithCall}, in the order they run.
 * - `viewWithUnresolved`: set for a call that is not a known form of `with`.
 *
 * @api part of phpstan node visitors
 */
final class ViewFunctionArgumentsNodeVisitor extends NodeVisitorAbstract
{
    /**
     * Whether the method the view is created in returns it.
     */
    public const RETURNED_ATTRIBUTE = 'viewReturned';

    /**
     * Whether the view is rendered where it is created.
     */
    public const RENDERED_ATTRIBUTE = 'viewRendered';

    public const RETURNS_ATTRIBUTE = 'viewReturns';

    /**
     * Macros Livewire adds to the view, which return it.
     */
    private const FLUENT_METHODS = ['layout', 'layoutData', 'extends', 'section', 'slot', 'title', 'response'];

    private const RENDER_METHODS = ['render', 'toHtml', 'renderSections', 'fragment', 'fragments', 'fragmentIf'];

    /**
     * Variables of the current function that hold a view, with the call that
     * created it, to connect `$view = view('x');` to a later
     * `$view->with(...)`.
     *
     * @var array<string, CallLike>
     */
    private array $viewRoots = [];

    /**
     * The `$viewRoots` of the enclosing scopes, outermost first.
     *
     * @var list<array<string, CallLike>>
     */
    private array $outerViewRoots = [];

    /**
     * The branches surrounding the current node, outermost first.
     *
     * @var list<BranchArm>
     */
    private array $currentPath = [];

    /**
     * The branch arms that start at a node not visited yet.
     *
     * @var SplObjectStorage<Node, BranchArm>
     */
    private SplObjectStorage $armStarts;

    /**
     * The path at each view-creating call held by a variable.
     *
     * @var SplObjectStorage<CallLike, list<BranchArm>>
     */
    private SplObjectStorage $rootPaths;

    /**
     * How many functions deep each of those calls is.
     *
     * @var SplObjectStorage<CallLike, int>
     */
    private SplObjectStorage $rootDepths;

    /**
     * Closures that a method returns, so that what they return counts as
     * returned by the method.
     *
     * @var SplObjectStorage<Node, true>
     */
    private SplObjectStorage $returnedClosures;

    /**
     * Whether what each enclosing function returns is returned by the method.
     *
     * @var list<bool>
     */
    private array $returnsForMethod = [];

    public function __construct()
    {
        $this->armStarts = new SplObjectStorage();
        $this->rootPaths = new SplObjectStorage();
        $this->rootDepths = new SplObjectStorage();
        $this->returnedClosures = new SplObjectStorage();
    }

    /**
     * @param Node[] $nodes
     */
    public function beforeTraverse(array $nodes): ?array
    {
        $this->viewRoots = [];
        $this->outerViewRoots = [];
        $this->currentPath = [];
        $this->armStarts = new SplObjectStorage();
        $this->rootPaths = new SplObjectStorage();
        $this->rootDepths = new SplObjectStorage();
        $this->returnedClosures = new SplObjectStorage();
        $this->returnsForMethod = [];

        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        // An arrow function returns its body, which still sees its variables.
        if ($node instanceof ArrowFunction) {
            $this->recordReturn($node->expr);
        }

        if ($node instanceof FunctionLike) {
            $this->viewRoots = array_pop($this->outerViewRoots) ?? [];
            array_pop($this->returnsForMethod);
        }

        // An inner call of a chain is left first, which is the order they run.
        if ($node instanceof MethodCall) {
            $this->recordWithCall($node);
            $this->recordRender($node);
        }

        if ($node instanceof Return_ && $node->expr instanceof Expr) {
            $this->recordReturn($node->expr);
        }

        if ($this->armStarts->offsetExists($node)) {
            array_pop($this->currentPath);
        }

        return null;
    }

    public function enterNode(Node $node): ?Node
    {
        if ($this->armStarts->offsetExists($node)) {
            $this->currentPath[] = $this->armStarts[$node];
        }

        $this->markBranchArms($node);

        if ($node instanceof Return_ && $node->expr instanceof Expr) {
            $this->markReturnedClosures($node->expr);
        }

        if ($node instanceof FunctionLike) {
            $this->returnsForMethod[] = $node instanceof ClassMethod || $this->returnedClosures->offsetExists($node);
            if ($node instanceof ArrowFunction) {
                $this->markReturnedClosures($node->expr);
            }

            $this->outerViewRoots[] = $this->viewRoots;
            $this->viewRoots = $this->viewRootsVisibleIn($node);

            return null;
        }

        if ($node instanceof Assign
            && $node->var instanceof Variable
            && is_string($node->var->name)
        ) {
            $root = $this->findChainRoot($node->expr);
            if ($root instanceof CallLike) {
                $this->viewRoots[$node->var->name] = $root;
                if (! $this->rootPaths->offsetExists($root)) {
                    $this->rootPaths[$root] = $this->currentPath;
                    $this->rootDepths[$root] = count($this->outerViewRoots);
                }
            } else {
                // Reassigned to something other than a view.
                unset($this->viewRoots[$node->var->name]);
            }

        }

        return null;
    }

    private function recordWithCall(MethodCall $methodCall): void
    {
        if (! $methodCall->name instanceof Identifier
            || ! str_starts_with($methodCall->name->name, 'with')
            // Sets $errors, which every view has.
            || $methodCall->name->name === 'withErrors'
            || $methodCall->isFirstClassCallable()
            || (count($methodCall->args) !== 1 && count($methodCall->args) !== 2)
        ) {
            return;
        }

        $root = $this->findChainRoot($methodCall->var);
        if (! $root instanceof CallLike) {
            return;
        }

        $isChained = $this->isChainedTo($root, $methodCall);
        $path = $isChained ? [] : $this->pathSince($root);
        if (! $isChained && ! $this->isInFunctionOf($root)) {
            // Nothing says whether or when the closure runs.
            $path[] = new BranchArm(new Branch(false), 0);
            $root->setAttribute('viewWithUnresolved', true);
        }

        $viewWithCall = $this->createWithCall($methodCall->name->name, $methodCall, $isChained, $path);
        if (! $viewWithCall instanceof ViewWithCall) {
            $root->setAttribute('viewWithUnresolved', true);

            return;
        }

        /** @var list<ViewWithCall> $viewWithCalls */
        $viewWithCalls = $root->getAttribute('viewWithCalls', []);
        $root->setAttribute('viewWithCalls', [...$viewWithCalls, $viewWithCall]);
    }

    private function recordRender(MethodCall $methodCall): void
    {
        if ($methodCall->name instanceof Identifier && in_array($methodCall->name->name, self::RENDER_METHODS, true)) {
            $this->findChainRoot($methodCall->var)
                ?->setAttribute(self::RENDERED_ATTRIBUTE, true);
        }
    }

    private function recordReturn(Expr $expr): void
    {
        foreach ($this->possibleResults($expr) as $result) {
            $root = $this->findChainRoot($result);
            if (! $root instanceof CallLike) {
                continue;
            }

            if (end($this->returnsForMethod)) {
                $root->setAttribute(self::RETURNED_ATTRIBUTE, true);
            }

            // A view that no variable holds cannot be changed after this.
            if (! $this->rootPaths->offsetExists($root) || ! $this->isInFunctionOf($root)) {
                continue;
            }

            /** @var list<ViewWithCall> $viewWithCalls */
            $viewWithCalls = $root->getAttribute('viewWithCalls', []);
            /** @var list<ViewReturn> $viewReturns */
            $viewReturns = $root->getAttribute(self::RETURNS_ATTRIBUTE, []);
            $root->setAttribute(self::RETURNS_ATTRIBUTE, [
                ...$viewReturns,
                new ViewReturn(count($viewWithCalls), $this->pathSince($root)),
            ]);
        }
    }

    private function markReturnedClosures(Expr $expr): void
    {
        if (! end($this->returnsForMethod)) {
            return;
        }

        foreach ($this->possibleResults($expr) as $result) {
            if ($result instanceof Closure || $result instanceof ArrowFunction) {
                $this->returnedClosures[$result] = true;
            }
        }
    }

    /**
     * The expressions one of which gives the value of this one.
     *
     * @return list<Expr>
     */
    private function possibleResults(Expr $expr): array
    {
        $results = match (true) {
            $expr instanceof Ternary => [$expr->if ?? $expr->cond, $expr->else],
            $expr instanceof Coalesce => [$expr->left, $expr->right],
            $expr instanceof Match_ => array_map(static fn (MatchArm $matchArm): Expr => $matchArm->body, $expr->arms),
            $expr instanceof Assign => [$expr->expr],
            default => null,
        };
        if ($results === null) {
            return [$expr];
        }

        return array_merge(...array_map($this->possibleResults(...), array_values($results)));
    }

    private function isInFunctionOf(CallLike $callLike): bool
    {
        return ! $this->rootDepths->offsetExists($callLike)
            || $this->rootDepths[$callLike] === count($this->outerViewRoots);
    }

    private function isChainedTo(CallLike $callLike, MethodCall $methodCall): bool
    {
        $expr = $methodCall->var;
        while ($expr !== $callLike) {
            if (! $expr instanceof MethodCall) {
                return false;
            }

            $expr = $expr->var;
        }

        return true;
    }

    /**
     * The branches entered since the view was created.
     *
     * @return list<BranchArm>
     */
    private function pathSince(CallLike $callLike): array
    {
        $rootPath = $this->rootPaths->offsetExists($callLike) ? $this->rootPaths[$callLike] : [];

        $shared = 0;
        while (isset($rootPath[$shared], $this->currentPath[$shared])
            && $rootPath[$shared]->isSameAs($this->currentPath[$shared])
        ) {
            ++$shared;
        }

        return array_slice($this->currentPath, $shared);
    }

    private function markBranchArms(Node $node): void
    {
        if ($node instanceof If_) {
            $arms = [$node->stmts];
            foreach ($node->elseifs as $elseIf) {
                $arms[] = $elseIf->stmts;
            }

            if ($node->else instanceof Else_) {
                $arms[] = $node->else->stmts;
            }

            $this->markArms($arms, $node->else instanceof Else_);
        } elseif ($node instanceof Switch_) {
            $this->markSwitch($node);
        } elseif ($node instanceof Match_) {
            $arms = [];
            foreach ($node->arms as $matchArm) {
                $arms[] = [$matchArm->body];
            }

            $this->markArms($arms, true);
        } elseif ($node instanceof Ternary) {
            $this->markArms([$node->if instanceof Expr ? [$node->if] : [], [$node->else]], true);
        } elseif ($node instanceof For_ || $node instanceof Foreach_ || $node instanceof While_) {
            $this->markArms([$node->stmts], false);
        } elseif ($node instanceof Catch_) {
            $this->markArms([$node->stmts], false);
        } elseif ($node instanceof BooleanAnd
            || $node instanceof BooleanOr
            || $node instanceof LogicalAnd
            || $node instanceof LogicalOr
            || $node instanceof Coalesce
        ) {
            $this->markArms([[$node->right]], false);
        }
    }

    private function markSwitch(Switch_ $switch): void
    {
        $arms = [];
        $continuingArms = [];
        $hasDefault = false;
        foreach ($switch->cases as $index => $case) {
            $arms[] = $case->stmts;
            $hasDefault = $hasDefault || ! $case->cond instanceof Expr;

            // A case without a break runs on into the next, which then decides.
            $last = $case->stmts === [] ? null : $case->stmts[count($case->stmts) - 1];
            $isLastCase = $index === count($switch->cases) - 1;
            if ($last instanceof Break_ || ($isLastCase && ! $this->leaves($case->stmts))) {
                $continuingArms[] = $index;
            }
        }

        $this->markArms($arms, $hasDefault, $continuingArms);
    }

    /**
     * @param list<array<Node>> $arms
     * @param list<int>|null $continuingArms
     */
    private function markArms(array $arms, bool $isExhaustive, ?array $continuingArms = null): void
    {
        $continuingArms ??= array_keys(array_filter($arms, fn (array $nodes): bool => ! $this->leaves($nodes)));

        $branch = new Branch($isExhaustive, $continuingArms);
        foreach ($arms as $arm => $nodes) {
            foreach ($nodes as $node) {
                $this->armStarts[$node] = new BranchArm($branch, $arm);
            }
        }
    }

    /**
     * Whether the code after these nodes is never reached through them.
     *
     * @param array<Node> $nodes
     */
    private function leaves(array $nodes): bool
    {
        $last = end($nodes);
        if ($last instanceof Expression) {
            $last = $last->expr;
        }

        return $last instanceof Return_
            || $last instanceof Break_
            || $last instanceof Continue_
            || $last instanceof Throw_
            || $last instanceof Exit_;
    }

    /**
     * The view variables still visible inside a function: what a closure
     * captures, or everything but the parameters for an arrow function.
     *
     * @return array<string, CallLike>
     */
    private function viewRootsVisibleIn(FunctionLike $functionLike): array
    {
        if ($functionLike instanceof Closure) {
            $captured = [];
            foreach ($functionLike->uses as $use) {
                if (is_string($use->var->name)) {
                    $captured[$use->var->name] = true;
                }
            }

            return array_intersect_key($this->viewRoots, $captured);
        }

        if (! $functionLike instanceof ArrowFunction) {
            return [];
        }

        $visible = $this->viewRoots;
        foreach ($functionLike->params as $param) {
            if ($param->var instanceof Variable && is_string($param->var->name)) {
                unset($visible[$param->var->name]);
            }
        }

        return $visible;
    }

    private function findChainRoot(Expr $expr): ?CallLike
    {
        $root = $expr;
        while (true) {
            if ($root instanceof Variable && is_string($root->name)) {
                return $this->viewRoots[$root->name] ?? null;
            }

            if ($root instanceof StaticCall || $root instanceof New_ || $root instanceof FuncCall) {
                return $root;
            }

            if (! $root instanceof MethodCall) {
                return null;
            }

            if (! $root->name instanceof Identifier) {
                return null;
            }

            if (! str_starts_with($root->name->name, 'with')
                && ! in_array($root->name->name, self::FLUENT_METHODS, true)
            ) {
                // A non-with method call (e.g. $factory->make('x')) is itself
                // the view-producing root.
                return $root;
            }

            $root = $root->var;
        }
    }

    /**
     * @param list<BranchArm> $path
     */
    private function createWithCall(string $name, MethodCall $methodCall, bool $isChained, array $path): ?ViewWithCall
    {
        if ($name === 'with') {
            $key = CallArguments::find($methodCall, 0, 'key');
            if (! $key instanceof Arg) {
                return null;
            }

            $value = CallArguments::find($methodCall, 1, 'value');
            if ($value instanceof Arg) {
                return new ViewWithCall($key->value, $value->value, $isChained, $path);
            }

            return CallArguments::hasSpread($methodCall)
                ? null
                : new ViewWithCall(null, $key->value, $isChained, $path);
        }

        // ->withKey($var) magic setter
        $args = $methodCall->getArgs();
        if (count($args) !== 1 || $args[0]->unpack) {
            return null;
        }

        return new ViewWithCall(new String_(Str::camel(substr($name, 4))), $args[0]->value, $isChained, $path);
    }
}
