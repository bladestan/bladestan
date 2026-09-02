<?php

declare(strict_types=1);

namespace Bladestan\ValueObject;

final class BranchArm
{
    public function __construct(
        public readonly Branch $branch,
        public readonly int $arm,
    ) {
    }

    public function isSameAs(self $other): bool
    {
        return $this->branch === $other->branch && $this->arm === $other->arm;
    }
}
