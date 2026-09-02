<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;

final class CallArguments
{
    /**
     * Null when the argument is not passed, or is hidden by a spread.
     */
    public static function find(CallLike $callLike, int $position, string $name): ?Arg
    {
        if ($callLike->isFirstClassCallable()) {
            return null;
        }

        $positionKnown = true;
        foreach ($callLike->getArgs() as $index => $arg) {
            if ($arg->unpack) {
                $positionKnown = false;
                continue;
            }

            if ($arg->name === null ? $positionKnown && $index === $position : $arg->name->toString() === $name) {
                return $arg;
            }
        }

        return null;
    }

    /**
     * Whether a static call is on this class, or on an alias of it, such as the
     * `\View` Laravel registers for a facade.
     */
    public static function isStaticCallOn(StaticCall $staticCall, string $className, Scope $scope): bool
    {
        if (! $staticCall->class instanceof Name) {
            return false;
        }

        if ((string) $staticCall->class === $className) {
            return true;
        }

        foreach ($scope->resolveTypeByName($staticCall->class)->getObjectClassReflections() as $classReflection) {
            if ($classReflection->getName() === $className) {
                return true;
            }
        }

        return false;
    }

    public static function hasSpread(CallLike $callLike): bool
    {
        if ($callLike->isFirstClassCallable()) {
            return false;
        }

        foreach ($callLike->getArgs() as $arg) {
            if ($arg->unpack) {
                return true;
            }
        }

        return false;
    }
}
