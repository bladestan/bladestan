<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\View\FileViewFinder;
use Illuminate\View\ViewName;
use InvalidArgumentException;

final class TemplateFilePathResolver
{
    /**
     * @throws InvalidArgumentException
     */
    public function resolveExistingFilePath(string $resolvedValue): string
    {
        $resolvedValue = ViewName::normalize($resolvedValue);

        /** @throws InvalidArgumentException */
        $view = resolve(ViewFactory::class)
            ->getFinder()
            ->find($resolvedValue);

        return $view;
    }

    /**
     * The files the view finder tries before $resolvedFilePath, or all it tries
     * when the view was not found (null). Creating any of them changes what the
     * name resolves to, so callers depend on their absence.
     *
     * Mirrors FileViewFinder; other finders yield nothing.
     *
     * @return list<string>
     */
    public function candidateFilePathsBefore(string $viewName, ?string $resolvedFilePath): array
    {
        $finder = resolve(ViewFactory::class)->getFinder();
        if (! $finder instanceof FileViewFinder) {
            return [];
        }

        $name = trim(ViewName::normalize($viewName));
        $paths = $finder->getPaths();

        $segments = explode(FileViewFinder::HINT_PATH_DELIMITER, $name);
        if (count($segments) === 2) {
            [$namespace, $name] = $segments;

            /** @var array<string, array<string>> $hints */
            $hints = $finder->getHints();
            $paths = $hints[$namespace] ?? [];
        }

        $candidates = [];
        foreach ($paths as $path) {
            foreach ($finder->getExtensions() as $extension) {
                $candidate = $path . '/' . str_replace('.', '/', $name) . '.' . $extension;
                if ($candidate === $resolvedFilePath) {
                    return $candidates;
                }

                $candidates[] = $candidate;
            }
        }

        // The finder found it some other way, so the candidates mean nothing.
        return $resolvedFilePath === null ? $candidates : [];
    }
}
