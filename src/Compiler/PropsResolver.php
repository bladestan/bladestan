<?php

declare(strict_types=1);

namespace Bladestan\Compiler;

use Bladestan\PhpParser\ArrayStringToArrayConverter;

/**
 * What an anonymous component declares with `@props` and `@aware`.
 *
 * @see \Bladestan\Tests\Compiler\PropsResolverTest
 */
final class PropsResolver
{
    private readonly BladeInertRegionMasker $bladeInertRegionMasker;

    private readonly PropsDirectiveExtractor $propsDirectiveExtractor;

    public function __construct(
        private readonly ArrayStringToArrayConverter $arrayStringToArrayConverter,
    ) {
        $this->bladeInertRegionMasker = new BladeInertRegionMasker();
        $this->propsDirectiveExtractor = new PropsDirectiveExtractor();
    }

    /**
     * Null when the template has no `@props`.
     *
     * @return array<string, string>|null prop name => PHPDoc type string
     */
    public function types(string $bladeContent): ?array
    {
        $arrayLiteral = $this->propsDirectiveExtractor->extractArrayLiteral($this->mask($bladeContent));
        if ($arrayLiteral === null) {
            return null;
        }

        return array_map($this->typeFromDefaultExpression(...), $this->defaults($arrayLiteral));
    }

    /**
     * The props with a default, which replaces a missing value and `null`.
     *
     * @return list<string>
     */
    public function namesWithDefault(string $bladeContent): array
    {
        $arrayLiteral = $this->propsDirectiveExtractor->extractArrayLiteral($this->mask($bladeContent));
        if ($arrayLiteral === null) {
            return [];
        }

        return array_keys(array_filter(
            $this->defaults($arrayLiteral),
            static fn (?string $default): bool => $default !== null,
        ));
    }

    /**
     * The variables that a surrounding component may provide.
     *
     * @return list<string>
     */
    public function awareNames(string $bladeContent): array
    {
        $arrayLiteral = $this->propsDirectiveExtractor->extractAwareArrayLiteral($this->mask($bladeContent));

        return $arrayLiteral === null ? [] : array_keys($this->defaults($arrayLiteral));
    }

    /**
     * Blade ignores directives in comments, `@verbatim` and `@php` blocks.
     */
    private function mask(string $bladeContent): string
    {
        return $this->bladeInertRegionMasker->mask($bladeContent, maskPhpBlocks: true);
    }

    /**
     * @return array<string, string|null> name => default expression, or null without one
     */
    private function defaults(string $arrayLiteral): array
    {
        $defaults = [];
        foreach ($this->arrayStringToArrayConverter->convert($arrayLiteral) as $key => $value) {
            if (is_string($key)) {
                $defaults[$key] = $value;
                continue;
            }

            // A bare name, still in its quotes.
            $name = trim($value, '\'"');
            if ($name !== '') {
                $defaults[$name] = null;
            }
        }

        return $defaults;
    }

    private function typeFromDefaultExpression(?string $defaultExpression): string
    {
        if ($defaultExpression === null) {
            return 'mixed';
        }

        $expression = trim($defaultExpression);

        return match (true) {
            preg_match('/^([\'"]).*\1$/s', $expression) === 1 => 'string',
            preg_match('/^-?\d+$/', $expression) === 1 => 'int',
            preg_match('/^-?\d*\.\d+$/', $expression) === 1 => 'float',
            preg_match('/^(true|false)$/i', $expression) === 1 => 'bool',
            preg_match('/^\[.*\]$/s', $expression) === 1, str_starts_with($expression, 'array(') => 'array',
            default => 'mixed',
        };
    }
}
