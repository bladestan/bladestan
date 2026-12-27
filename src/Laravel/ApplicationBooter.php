<?php

declare(strict_types=1);

namespace Bladestan\Laravel;

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Larastan\Larastan\ApplicationResolver;
use Orchestra\Testbench\Concerns\CreatesApplication;
use Throwable;

/**
 * Boots the project's Laravel application, once per process.
 *
 * Not left to bootstrap.php, because PHPStan asks the result-cache value
 * extensions for values before it runs bootstrap files. A forked worker boots
 * its own application rather than sharing the parent's connections.
 */
final class ApplicationBooter
{
    /**
     * Referred to by name because Lumen is not a dependency.
     */
    private const LUMEN_APPLICATION = 'Laravel\Lumen\Application';

    private static ?int $bootedPid = null;

    private static ?Container $container = null;

    /**
     * Re-thrown on later calls instead of retrying, which would register
     * service providers twice.
     */
    private static ?Throwable $throwable = null;

    /**
     * Null when the project has no application to boot.
     *
     * @throws Throwable when the application exists but its boot fails
     */
    public static function boot(): ?Container
    {
        // Without getmypid() there is no forking either, so any constant will
        // do.
        $pid = getmypid() ?: 0;

        if (self::$bootedPid === $pid) {
            if (self::$throwable instanceof Throwable) {
                throw self::$throwable;
            }

            return self::$container;
        }

        self::$bootedPid = $pid;
        self::$container = null;
        self::$throwable = null;

        if (! defined('LARAVEL_START')) {
            define('LARAVEL_START', microtime(true));
        }

        // Booting installs Laravel's global error handlers, which would
        // intercept PHPStan's errors. Remember the current ones to restore
        // afterwards. Setting and restoring is the only way to read them.
        $previousErrorHandler = set_error_handler(static fn (): bool => false);
        restore_error_handler();
        $previousExceptionHandler = set_exception_handler(null);
        restore_exception_handler();

        try {
            self::$container = self::createAndBoot();
        } catch (Throwable $throwable) {
            self::$throwable = $throwable;

            throw $throwable;
        } finally {
            self::restoreHandlers($previousErrorHandler, $previousExceptionHandler);
        }

        return self::$container;
    }

    /**
     * @throws Throwable
     */
    private static function createAndBoot(): ?Container
    {
        $application = self::createApplication();
        if (! $application instanceof Container) {
            return null;
        }

        if ($application instanceof Application) {
            $application->make(Kernel::class)
                ->bootstrap();
        } elseif (is_a($application, self::LUMEN_APPLICATION)) {
            // Lumen has no console kernel to bootstrap; its application boots
            // itself.
            call_user_func([$application, 'boot']);
        } else {
            return null;
        }

        if (! defined('LARAVEL_VERSION')) {
            define('LARAVEL_VERSION', call_user_func([$application, 'version']));
        }

        return $application;
    }

    /**
     * @throws Throwable
     */
    private static function createApplication(): mixed
    {
        $workingDirectory = getcwd();

        // Applications and local development.
        if ($workingDirectory !== false && file_exists($applicationPath = $workingDirectory . '/bootstrap/app.php')) {
            return require $applicationPath;
        }

        // Run from outside the project. PHPStan's own phar is listed too, but
        // has no application.
        foreach (InstalledVersions::getAllRawData() as $installed) {
            if (file_exists($applicationPath = $installed['root']['install_path'] . '/bootstrap/app.php')) {
                return require $applicationPath;
            }
        }

        // Packages.
        if (trait_exists(CreatesApplication::class)) {
            return ApplicationResolver::resolve();
        }

        return null;
    }

    /**
     * Pop handlers until those from before the boot are back on top. Bounded,
     * in case they never turn up.
     */
    private static function restoreHandlers(?callable $previousErrorHandler, ?callable $previousExceptionHandler): void
    {
        for ($i = 0; $i < 16; $i++) {
            $currentErrorHandler = set_error_handler(static fn (): bool => false);
            restore_error_handler();
            if ($currentErrorHandler === $previousErrorHandler) {
                break;
            }

            restore_error_handler();
        }

        for ($i = 0; $i < 16; $i++) {
            $currentExceptionHandler = set_exception_handler(null);
            restore_exception_handler();
            if ($currentExceptionHandler === $previousExceptionHandler) {
                break;
            }

            restore_exception_handler();
        }
    }
}
