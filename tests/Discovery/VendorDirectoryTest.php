<?php

declare(strict_types=1);

namespace Bladestan\Tests\Discovery;

use Bladestan\Discovery\VendorDirectory;
use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\TestCase;

final class VendorDirectoryTest extends TestCase
{
    private const PROJECT = __DIR__ . '/../..';

    public function testAnInstalledPackageIsInTheVendorDirectory(): void
    {
        $this->assertTrue(VendorDirectory::contains($this->project() . '/vendor/laravel/framework/view.blade.php'));
    }

    public function testAVendorDirectoryMayHaveAnyName(): void
    {
        $classLoader = new ClassLoader('/srv/shop/lib/packages');
        $classLoader->register();

        try {
            $this->assertTrue(VendorDirectory::contains('/srv/shop/lib/packages/acme/pager/links.blade.php'));
            $this->assertFalse(VendorDirectory::contains('/srv/shop/lib/packages-views/links.blade.php'));
        } finally {
            $classLoader->unregister();
        }
    }

    public function testViewsPublishedByTheProjectAreNot(): void
    {
        $this->assertFalse(VendorDirectory::contains(
            $this->project() . '/tests/skeleton/resources/views/vendor/pager/links.blade.php',
        ));
    }

    public function testAProjectBelowADirectoryNamedVendorIsNot(): void
    {
        $this->assertFalse(VendorDirectory::contains('/srv/vendor/shop/resources/views/home.blade.php'));
    }

    private function project(): string
    {
        return realpath(self::PROJECT) ?: self::PROJECT;
    }
}
