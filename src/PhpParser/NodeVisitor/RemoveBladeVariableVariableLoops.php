<?php

declare(strict_types=1);

namespace Bladestan\PhpParser\NodeVisitor;

use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;

/**
 * Removes the loops `@props` and `@aware` compile to. They write variables by
 * runtime name (`$$__key`), which makes PHPStan forget the type of every
 * variable in scope. The compiler declares the props' types itself.
 */
final class RemoveBladeVariableVariableLoops extends NodeVisitorAbstract
{
    private readonly NodeFinder $nodeFinder;

    public function __construct()
    {
        $this->nodeFinder = new NodeFinder();
    }

    public function leaveNode(Node $node): ?int
    {
        if (! $node instanceof Foreach_) {
            return null;
        }

        $write = $this->nodeFinder->findFirst($node->stmts, function (Node $node): bool {
            if ($node instanceof Assign || $node instanceof AssignOp || $node instanceof AssignRef) {
                return $this->isBladeVariableVariable($node->var);
            }

            if ($node instanceof Unset_) {
                foreach ($node->vars as $var) {
                    if ($this->isBladeVariableVariable($var)) {
                        return true;
                    }
                }
            }

            return false;
        });

        return $write instanceof Node ? NodeVisitor::REMOVE_NODE : null;
    }

    private function isBladeVariableVariable(Node $node): bool
    {
        return $node instanceof Variable
            && $node->name instanceof Variable
            && is_string($node->name->name)
            && str_starts_with($node->name->name, '__');
    }
}
