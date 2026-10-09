<?php

declare(strict_types=1);

namespace Bladestan\PHPStan;

use Bladestan\Compiler\ViewDataResolver;
use Bladestan\Laravel\ApplicationBooter;
use Bladestan\Laravel\BladeEnvironmentDescriber;
use Illuminate\Contracts\Container\Container as LaravelContainer;
use Illuminate\View\Compilers\BladeCompiler;
use PHPStan\Analyser\ResultCache\ResultCacheValueExtension;
use PHPStan\DependencyInjection\Container;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;
use Throwable;

/**
 * Lets PHPStan's result cache notice changes to the application configuration a
 * template was compiled against, which typically lives in service providers.
 *
 * @see \Bladestan\Tests\PHPStan\BladeEnvironmentValueExtensionTest
 */
final class BladeEnvironmentValueExtension implements ResultCacheValueExtension
{
    public const COMPILER = 'compiler';

    public const SHARED = 'shared';

    public const FINDER = 'finder';

    private const COMPOSER_PREFIX = 'composer:';

    /**
     * The configuration does not change during a run.
     *
     * @var array<string, string>
     */
    private array $values = [];

    public function __construct(
        private readonly Container $container,
        private readonly ViewDataResolver $viewDataResolver,
        private readonly BladeEnvironmentDescriber $bladeEnvironmentDescriber,
    ) {
    }

    public static function composerKey(string $viewName): string
    {
        return self::COMPOSER_PREFIX . $viewName;
    }

    public function getValue(string $key): string
    {
        return $this->values[$key] ??= $this->computeValue($key);
    }

    public function keyToResultCache(string $key): string
    {
        return $key;
    }

    public function keyFromResultCache(string $storedKey): string
    {
        return $storedKey;
    }

    private function computeValue(string $key): string
    {
        // PHPStan asks for these values before it runs bootstrap files.
        try {
            $application = ApplicationBooter::boot();
        } catch (Throwable $throwable) {
            return 'unbootable: ' . hash('xxh128', $throwable->getMessage());
        }

        if (! $application instanceof LaravelContainer) {
            return 'no application';
        }

        try {
            $description = match (true) {
                // PHPStan's container has the instance that compiles templates.
                $key === self::COMPILER => $this->bladeEnvironmentDescriber->describeCompiler(
                    $this->container->getByType(BladeCompiler::class)
                ),
                $key === self::SHARED => $this->describeTypes($this->viewDataResolver->shared()),
                $key === self::FINDER => $this->bladeEnvironmentDescriber->describeFinder(),
                str_starts_with($key, self::COMPOSER_PREFIX) => $this->describeTypes(
                    $this->viewDataResolver->composed(substr($key, strlen(self::COMPOSER_PREFIX)))
                ),
                default => 'unknown key',
            };
        } catch (Throwable $throwable) {
            // The compiler reports the same failure against the template, so
            // the failure is what the template was analysed against.
            $description = 'error: ' . $throwable->getMessage();
        }

        return hash('xxh128', $description);
    }

    /**
     * @param array<string, Type> $types
     */
    private function describeTypes(array $types): string
    {
        $described = [];
        foreach ($types as $name => $type) {
            $described[$name] = $type->describe(VerbosityLevel::precise());
        }

        ksort($described);

        return serialize($described);
    }
}
