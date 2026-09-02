<?php

declare(strict_types=1);

namespace Bladestan\Compiler;

/**
 * Blanks out the regions where Blade ignores directives (comments, `@verbatim`,
 * and optionally `@php` blocks), so scanning the raw template for `@extends`,
 * `@props` or a signature does not match text Blade would not.
 *
 * Regions become whitespace of the same length with newlines kept, so offsets
 * and line numbers still apply to the original.
 *
 * @see \Bladestan\Tests\Compiler\BladeInertRegionMaskerTest
 */
final class BladeInertRegionMasker
{
    /**
     * Same pattern as Blade's, for the default `{{`/`}}` content tags.
     */
    private const COMMENT_REGEX = '/\{\{--.*?--\}\}/s';

    /**
     * The lookbehind mirrors Blade: `@@verbatim` is an escaped literal, not a block opener.
     */
    private const VERBATIM_REGEX = '/(?<!@)@verbatim.*?@endverbatim/s';

    /**
     * Same pattern as Blade's `storePhpBlocks()`. The inline `@php(...)` form
     * has no `@endphp` and is an ordinary directive.
     */
    private const PHP_BLOCK_REGEX = '/(?<!@)@php.*?@endphp/s';

    /**
     * Masks in the order Blade stores these blocks, so overlapping regions
     * resolve the same way.
     *
     * @param bool $maskPhpBlocks For directive scans. Leave false when looking for the signature, which sits in a `@php` block.
     */
    public function mask(string $bladeContent, bool $maskPhpBlocks = false): string
    {
        $masked = preg_replace_callback(
            self::VERBATIM_REGEX,
            static fn (array $matches): string => self::blank($matches[0]),
            $bladeContent,
        ) ?? $bladeContent;

        if ($maskPhpBlocks) {
            $masked = preg_replace_callback(
                self::PHP_BLOCK_REGEX,
                static fn (array $matches): string => self::blank($matches[0]),
                $masked,
            ) ?? $masked;
        }

        return preg_replace_callback(
            self::COMMENT_REGEX,
            static fn (array $matches): string => self::blank($matches[0]),
            $masked,
        ) ?? $masked;
    }

    private static function blank(string $text): string
    {
        return preg_replace('/[^\n]/', ' ', $text) ?? $text;
    }
}
