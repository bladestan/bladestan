<?php

declare(strict_types=1);

namespace Bladestan\ValueObject;

use PhpParser\Node\Expr;

/**
 * One `->with(...)` call on a view.
 */
final class ViewWithCall
{
    /**
     * @param Expr|null $key Null when `$value` holds a whole array of variables
     * @param bool $isChained Whether it follows the view-creating call in the same expression, so that both see the
     *     same variables
     * @param list<BranchArm> $path The branches entered since the view was created, outermost first
     */
    public function __construct(
        public readonly ?Expr $key,
        public readonly Expr $value,
        public readonly bool $isChained,
        public readonly array $path,
    ) {
    }
}
