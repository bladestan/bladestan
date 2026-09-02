<?php

declare(strict_types=1);

namespace Bladestan\Discovery;

/**
 * Tells templates installed by Composer apart from the project's own.
 *
 * Looks for Composer's autoloader because the directory name is not enough:
 * package views are published to `resources/views/vendor`, and a project may
 * itself sit below a directory called `vendor`.
 *
 * @see \Bladestan\Tests\Discovery\VendorDirectoryTest
 */
final class VendorDirectory
{
    private const SEGMENT = '/vendor/';

    /**
     * @var array<string, bool>
     */
    private static array $isComposerDirectory = [];

    public static function contains(string $path): bool
    {
        $path = str_replace('\\', '/', $path);

        $offset = 0;
        while (($position = strpos($path, self::SEGMENT, $offset)) !== false) {
            $directory = substr($path, 0, $position + strlen(self::SEGMENT));
            if (self::$isComposerDirectory[$directory] ??= is_file($directory . 'autoload.php')) {
                return true;
            }

            // Keep the closing slash, so `vendor/vendor/` is seen as two.
            $offset = $position + strlen(self::SEGMENT) - 1;
        }

        return false;
    }
}
