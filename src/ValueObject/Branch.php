<?php

declare(strict_types=1);

namespace Bladestan\ValueObject;

/**
 * A construct of which at most one arm runs, such as an `if` or a `match`.
 */
final class Branch
{
    /**
     * @param bool $exhaustive Whether one of the arms always runs
     * @param list<int> $continuingArms The arms after which execution carries on past the branch
     */
    public function __construct(
        public readonly bool $exhaustive,
        public readonly array $continuingArms = [],
    ) {
    }
}
