<?php

declare(strict_types=1);

namespace Bladestan\Discovery;

use Composer\Autoload\ClassLoader;

/**
 * Tells templates installed by Composer apart from the project's own.
 *
 * Composer knows where the running autoloaders are installed, whatever the
 * directory is called. An install that is not loaded, such as a tool's own, is
 * recognised by its autoloader file, because the name `vendor` is not enough:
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

        foreach (array_keys(ClassLoader::getRegisteredLoaders()) as $vendorDirectory) {
            if (str_starts_with($path, rtrim(str_replace('\\', '/', $vendorDirectory), '/') . '/')) {
                return true;
            }
        }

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
