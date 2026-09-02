<?php

declare(strict_types=1);

namespace Bladestan\Tests\Compiler;

use App\Contexts\Widgets\AliasedWidget;
use App\Livewire\WiredComponent;
use Bladestan\Compiler\LivewireComponentClassResolver;
use PHPStan\Testing\PHPStanTestCase;

final class LivewireComponentClassResolverTest extends PHPStanTestCase
{
    private LivewireComponentClassResolver $livewireComponentClassResolver;

    protected function setUp(): void
    {
        parent::setUp();

        // Boots the Laravel application, which holds the Livewire registrations.
        self::getContainer();

        $this->livewireComponentClassResolver = new LivewireComponentClassResolver();
    }

    public function testAliasedComponentResolvesToItsRegisteredClass(): void
    {
        // Registered outside livewire.class_namespace, which would give App\Livewire\Cart\Preview.
        $this->assertSame(
            AliasedWidget::class,
            $this->livewireComponentClassResolver->resolve('cart.preview'),
        );
    }

    public function testDiscoveredComponentResolvesWithoutALeadingBackslash(): void
    {
        // Livewire may return a discovered class with a leading backslash.
        $this->assertSame(
            WiredComponent::class,
            $this->livewireComponentClassResolver->resolve('wired-component'),
        );
    }

    public function testUnknownComponentResolvesToNull(): void
    {
        $this->assertNull($this->livewireComponentClassResolver->resolve('does.not.exist'));
    }

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../config/extension.neon'];
    }
}
