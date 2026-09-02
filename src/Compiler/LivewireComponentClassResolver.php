<?php

declare(strict_types=1);

namespace Bladestan\Compiler;

use Illuminate\Container\Container;
use Livewire\Component as LivewireComponent;
use Throwable;

/**
 * Asks Livewire which class backs a component name. The configured class
 * namespace is not enough: components can also be registered explicitly, by a
 * missing-component hook, or as `Name\Index`.
 *
 * @see \Bladestan\Tests\Compiler\LivewireComponentClassResolverTest
 */
final class LivewireComponentClassResolver
{
    /**
     * Container binding => method that resolves a name, for Livewire 3 and 4.
     *
     * Livewire 4's factory knows more names than its finder, but compiles
     * single-file components to disk to answer, into classes PHPStan cannot
     * autoload.
     *
     * @var array<string, string>
     */
    private const RESOLVER_BINDINGS = [
        'Livewire\\Mechanisms\\ComponentRegistry' => 'getClass',
        'livewire.finder' => 'resolveClassComponentClassName',
    ];

    /**
     * @return class-string<LivewireComponent>|null
     */
    public function resolve(string $componentName): ?string
    {
        foreach (self::RESOLVER_BINDINGS as $abstract => $method) {
            // A discovered component's class name has a leading backslash.
            $class = ltrim($this->ask($abstract, $method, $componentName) ?? '', '\\');

            if ($class === '') {
                continue;
            }

            if (class_exists($class) && is_subclass_of($class, LivewireComponent::class)) {
                /** @var class-string<LivewireComponent> $class */
                return $class;
            }
        }

        return null;
    }

    private function ask(string $abstract, string $method, string $componentName): ?string
    {
        try {
            $container = Container::getInstance();

            // An unbound resolver would be built without any registrations.
            if (! $container->bound($abstract)) {
                return null;
            }

            $resolver = $container->make($abstract);
            if (! is_object($resolver) || ! method_exists($resolver, $method)) {
                return null;
            }

            $class = $resolver->{$method}($componentName);
        } catch (Throwable) {
            // Livewire 3 throws for an unknown name; Livewire 4 returns null.
            return null;
        }

        return is_string($class) ? $class : null;
    }
}
