<?php

declare(strict_types=1);

namespace Bladestan\Discovery;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RecursiveRegexIterator;
use RegexIterator;
use SplFileInfo;
use UnexpectedValueException;

/**
 * Finds `*.blade.php` files recursively, following symlinks as Laravel's view
 * finder and PHPStan do.
 */
final class BladeFileIterator
{
    /**
     * @return iterable<SplFileInfo>
     * @throws UnexpectedValueException
     */
    public static function over(string $directory): iterable
    {
        $recursiveDirectoryIterator = new RecursiveDirectoryIterator(
            $directory,
            FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS,
        );
        $recursiveIteratorIterator = new RecursiveIteratorIterator($recursiveDirectoryIterator);
        $regexIterator = new RegexIterator($recursiveIteratorIterator, '/\.blade\.php$/', RecursiveRegexIterator::MATCH);

        /** @var SplFileInfo $fileInfo */
        foreach ($regexIterator as $fileInfo) {
            yield $fileInfo;
        }
    }
}
