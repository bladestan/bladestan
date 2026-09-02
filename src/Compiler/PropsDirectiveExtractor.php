<?php

declare(strict_types=1);

namespace Bladestan\Compiler;

/**
 * @see \Bladestan\Tests\Compiler\PropsDirectiveExtractorTest
 */
final class PropsDirectiveExtractor
{
    /**
     * Group 1 is the array literal, with nested brackets balanced by recursion.
     * A bracket inside a string literal is not recognised as such.
     *
     * @var string
     */
    private const DIRECTIVE_REGEX = '/@%s\s*\(\s*(\[(?:[^\[\]]++|(?1))*+\])\s*\)/s';

    /**
     * The `[...]` of the first `@props`, or null without one.
     */
    public function extractArrayLiteral(string $content): ?string
    {
        return $this->firstArrayLiteral('props', $content);
    }

    /**
     * The `[...]` of the first `@aware`, or null without one.
     */
    public function extractAwareArrayLiteral(string $content): ?string
    {
        return $this->firstArrayLiteral('aware', $content);
    }

    /**
     * The full text of each `@props` and `@aware`, for change detection.
     *
     * @return list<string>
     */
    public function all(string $content): array
    {
        if (preg_match_all(sprintf(self::DIRECTIVE_REGEX, '(?:props|aware)'), $content, $matches) < 1) {
            return [];
        }

        return $matches[0];
    }

    private function firstArrayLiteral(string $directive, string $content): ?string
    {
        if (preg_match(sprintf(self::DIRECTIVE_REGEX, $directive), $content, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }
}
