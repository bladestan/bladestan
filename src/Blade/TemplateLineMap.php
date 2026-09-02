<?php

declare(strict_types=1);

namespace Bladestan\Blade;

/**
 * Maps a line of compiled PHP back to the template line it came from.
 *
 * Only compiled lines that begin a template line have an anchor; the rest
 * belong to the nearest anchor above. The preamble of `@var` annotations has no
 * template counterpart and maps to line 1.
 */
final class TemplateLineMap
{
    /**
     * @param array<int, int> $anchors Compiled line => template line, ascending by key
     */
    private function __construct(
        private readonly array $anchors,
    ) {
    }

    /**
     * @param array<int, array<string, int>> $phpToTemplateLines As produced by
     *        PhpLineToTemplateLineResolver: compiled line => [template file => template line]
     */
    public static function fromResolvedLines(array $phpToTemplateLines): self
    {
        $anchors = [];
        foreach ($phpToTemplateLines as $phpLine => $templateLines) {
            $templateLine = reset($templateLines);
            if ($templateLine === false) {
                continue;
            }

            $anchors[$phpLine] = $templateLine;
        }

        ksort($anchors);

        return new self($anchors);
    }

    public function templateLine(int $phpLine): int
    {
        $found = 1;

        foreach ($this->anchors as $anchorLine => $templateLine) {
            if ($anchorLine > $phpLine) {
                break;
            }

            $found = $templateLine;
        }

        return $found;
    }
}
