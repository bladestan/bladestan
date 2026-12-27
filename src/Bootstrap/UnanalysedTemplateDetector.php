<?php

declare(strict_types=1);

namespace Bladestan\Bootstrap;

use function rtrim;
use function str_starts_with;

/**
 * Finds view directories missing from PHPStan's `paths`, whose templates would
 * otherwise go unchecked without any sign of it.
 */
final class UnanalysedTemplateDetector
{
    /**
     * All paths must be absolute, with forward slashes and no trailing slash.
     *
     * @param list<string> $analysedPaths
     * @param list<string> $viewRoots
     * @return list<string>
     */
    public function unreachedRoots(array $analysedPaths, array $viewRoots): array
    {
        $unreached = [];

        foreach ($viewRoots as $viewRoot) {
            if ($this->isReached($viewRoot, $analysedPaths)) {
                continue;
            }

            $unreached[] = $viewRoot;
        }

        return $unreached;
    }

    /**
     * @param list<string> $analysedPaths
     */
    private function isReached(string $viewRoot, array $analysedPaths): bool
    {
        $viewRootPrefix = rtrim($viewRoot, '/') . '/';

        foreach ($analysedPaths as $analysedPath) {
            if ($analysedPath === $viewRoot) {
                return true;
            }

            if (str_starts_with($viewRoot, rtrim($analysedPath, '/') . '/')) {
                return true;
            }

            if (str_starts_with($analysedPath, $viewRootPrefix)) {
                return true;
            }
        }

        return false;
    }
}
