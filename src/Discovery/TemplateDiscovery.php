<?php

declare(strict_types=1);

namespace Bladestan\Discovery;

use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\View\FileViewFinder;
use SplFileInfo;
use UnexpectedValueException;

/**
 * Discovers the project's templates and their view names, using Laravel's view
 * finder.
 */
final class TemplateDiscovery
{
    /**
     * @var array<string, non-empty-list<string>>|null
     */
    private ?array $viewNames = null;

    /**
     * @return array<string, string> absoluteFilePath => viewName
     * @throws UnexpectedValueException
     */
    public function discoverTemplates(): array
    {
        return array_map(static fn (array $viewNames): string => $viewNames[0], $this->discoverViewNames());
    }

    /**
     * Every view name each template can be rendered under, namespaced ones
     * first.
     *
     * Livewire registers `views/layouts` as a namespace, making one file both
     * `layouts.app` and `layouts::app`. Laravel treats these as different
     * views, with separate composers. A name that resolves to another file is
     * only kept when the template has no other.
     *
     * @return array<string, non-empty-list<string>> absoluteFilePath => viewNames
     * @throws UnexpectedValueException
     */
    public function discoverViewNames(): array
    {
        if (is_array($this->viewNames)) {
            return $this->viewNames;
        }

        $finder = resolve(ViewFactory::class)->getFinder();
        assert($finder instanceof FileViewFinder);

        /** @var array<string, array<string>> $hints */
        $hints = $finder->getHints();

        $locations = [[null, $finder->getPaths()]];
        foreach ($hints as $namespace => $paths) {
            $locations[] = [$namespace, $paths];
        }

        $owners = [];
        $viewNames = [];
        $shadowedNames = [];
        foreach ($locations as [$namespace, $paths]) {
            foreach ($paths as $path) {
                foreach ($this->discoverInPath($path, $namespace) as $file => $viewName) {
                    // A dot in the file name is a directory separator to the
                    // finder, so it never finds such a file by its name.
                    $isAddressable = ! str_contains(basename($file, '.blade.php'), '.');
                    if ($isAddressable && ($owners[$viewName] ??= $file) === $file) {
                        $viewNames[$file] = [$viewName, ...($viewNames[$file] ?? [])];
                    } else {
                        $shadowedNames[$file] = [$viewName];
                    }
                }
            }
        }

        return $this->viewNames = $viewNames + $shadowedNames;
    }

    /**
     * @return list<string>
     * @throws UnexpectedValueException
     */
    public function getFilePaths(): array
    {
        return array_keys($this->discoverTemplates());
    }

    /**
     * Those of installed packages are left out, since they are not analysed.
     *
     * @return list<string> Absolute real paths, deduplicated
     */
    public function getViewRoots(): array
    {
        $finder = resolve(ViewFactory::class)->getFinder();
        assert($finder instanceof FileViewFinder);

        /** @var array<array<string>> $hints */
        $hints = $finder->getHints();

        $roots = [];
        foreach ([...$finder->getPaths(), ...array_merge(...array_values($hints) ?: [[]])] as $path) {
            $realPath = realpath((string) $path);
            if ($realPath === false) {
                continue;
            }

            if (VendorDirectory::contains($realPath)) {
                continue;
            }

            $roots[$realPath] = true;
        }

        return array_keys($roots);
    }

    /**
     * @return array<string, string> absoluteFilePath => viewName
     * @throws UnexpectedValueException
     */
    private function discoverInPath(string $path, ?string $namespace): array
    {
        if (! is_dir($path)) {
            return [];
        }

        $realPath = realpath($path);
        if ($realPath === false) {
            return [];
        }

        $map = [];

        /** @var SplFileInfo $fileInfo */
        foreach (BladeFileIterator::over($realPath) as $fileInfo) {
            $absolutePath = $fileInfo->getPathname();

            $relativePath = substr($absolutePath, strlen($realPath) + 1);
            $viewName = $this->viewNameFromRelativePath($relativePath);

            if ($namespace !== null) {
                $viewName = $namespace . '::' . $viewName;
            }

            $map[$absolutePath] = $viewName;
        }

        return $map;
    }

    /**
     * `layouts/app.blade.php` becomes `layouts.app`. Dots already in a file
     * name are kept, and only the last `.blade.php` is removed.
     */
    private function viewNameFromRelativePath(string $relativePath): string
    {
        $withoutSuffix = substr($relativePath, 0, -strlen('.blade.php'));

        return str_replace(DIRECTORY_SEPARATOR, '.', $withoutSuffix);
    }
}
