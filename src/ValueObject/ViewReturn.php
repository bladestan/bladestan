<?php

declare(strict_types=1);

namespace Bladestan\ValueObject;

/**
 * One `return` of a view, which only the `->with()` calls before it reach.
 */
final class ViewReturn
{
    /**
     * @param int $precedingWithCalls How many of the recorded calls come before it
     * @param list<BranchArm> $path The branches entered since the view was created, outermost first
     */
    public function __construct(
        public readonly int $precedingWithCalls,
        public readonly array $path,
    ) {
    }
}
