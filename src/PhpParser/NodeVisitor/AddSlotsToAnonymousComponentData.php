<?php

declare(strict_types=1);

namespace Bladestan\PhpParser\NodeVisitor;

use Illuminate\Support\Str;
use Illuminate\View\AnonymousComponent;
use Illuminate\View\ComponentSlot;
use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Plus;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeVisitorAbstract;

/**
 * Adds what else reaches an anonymous component's view to the data it is
 * created with, so that a call site shows all of it: named slots, and
 * attributes like `user_id`, which Blade camelizes in the data only.
 */
final class AddSlotsToAnonymousComponentData extends NodeVisitorAbstract
{
    /**
     * Of the component created last, until it is started.
     */
    private ?Array_ $array = null;

    /**
     * Of the components being rendered, innermost last. Null for one that is
     * not an anonymous component.
     *
     * @var list<Array_|null>
     */
    private array $openData = [];

    public function enterNode(Node $node): null
    {
        if ($node instanceof Assign && $node->var instanceof Variable && $node->var->name === 'component') {
            $this->array = $this->anonymousComponentData($node->expr);

            return null;
        }

        if (! $node instanceof MethodCall || ! $node->var instanceof Variable || ! $node->name instanceof Identifier) {
            return null;
        }

        match ([$node->var->name, $node->name->name]) {
            ['__env', 'startComponent'], ['__env', 'startComponentFirst'] => $this->start(),
            ['__env', 'renderComponent'] => array_pop($this->openData),
            ['__env', 'slot'] => $this->addSlot($node),
            ['component', 'withAttributes'] => $this->addAttributes($node),
            default => null,
        };

        return null;
    }

    private function start(): void
    {
        $this->openData[] = $this->array;
        $this->array = null;
    }

    private function anonymousComponentData(Expr $expr): ?Array_
    {
        if (! $expr instanceof StaticCall
            || ! $expr->class instanceof Name
            || $expr->class->toString() !== AnonymousComponent::class
        ) {
            return null;
        }

        $arguments = ($expr->getArgs()[0] ?? null)?->value;
        if ($arguments instanceof Plus) {
            $arguments = $arguments->left;
        }

        $data = $arguments instanceof Array_ ? $this->findItem($arguments, 'data')?->value : null;

        return $data instanceof Array_ ? $data : null;
    }

    private function addSlot(MethodCall $methodCall): void
    {
        $data = end($this->openData);
        $args = $methodCall->getArgs();
        if (! $data instanceof Array_ || $args === []) {
            return;
        }

        $name = $args[0]->value;
        $content = ($args[1] ?? null)?->value;
        $hasContent = $content instanceof Expr
            && (! $content instanceof ConstFetch || $content->name->toLowerString() !== 'null');
        $value = $hasContent ? $content : new New_(new FullyQualified(ComponentSlot::class));

        $existing = $name instanceof String_ ? $this->findItem($data, $name->value) : null;
        if ($existing instanceof ArrayItem) {
            $existing->value = $value;

            return;
        }

        $data->items[] = new ArrayItem($value, $name);
    }

    private function addAttributes(MethodCall $methodCall): void
    {
        $data = end($this->openData);
        $attributes = ($methodCall->getArgs()[0] ?? null)?->value;
        if (! $data instanceof Array_ || ! $attributes instanceof Array_) {
            return;
        }

        foreach ($attributes->items as $attribute) {
            if (! $attribute->key instanceof String_) {
                continue;
            }

            $name = $attribute->key->value;
            // The data has the value as it is before Blade escapes it.
            $camelized = $this->findItem($data, Str::camel($name));
            if ($camelized instanceof ArrayItem
                && preg_match('/^[a-zA-Z_]\w*$/', $name) === 1
                && ! $this->findItem($data, $name) instanceof ArrayItem
            ) {
                $data->items[] = new ArrayItem($camelized->value, new String_($name));
            }
        }
    }

    private function findItem(Array_ $array, string $key): ?ArrayItem
    {
        foreach ($array->items as $item) {
            if ($item->key instanceof String_ && $item->key->value === $key) {
                return $item;
            }
        }

        return null;
    }
}
