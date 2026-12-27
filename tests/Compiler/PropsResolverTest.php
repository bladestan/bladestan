<?php

declare(strict_types=1);

namespace Bladestan\Tests\Compiler;

use Bladestan\Compiler\PropsResolver;
use PHPStan\Testing\PHPStanTestCase;

final class PropsResolverTest extends PHPStanTestCase
{
    private PropsResolver $propsResolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->propsResolver = self::getContainer()->getByType(PropsResolver::class);
    }

    public function testTypesReturnsOnlyPropsTypedFromDefaults(): void
    {
        $signature = $this->propsResolver->types(
            "@props(['url', 'selected', 'label', 'indent' => false])\n<a href=\"{{ \$url }}\">{{ \$label }}</a>",
        );

        // A caller passes props, not Blade's own $slot, $attributes and $componentName.
        $this->assertSame(
            [
                'url' => 'mixed',
                'selected' => 'mixed',
                'label' => 'mixed',
                'indent' => 'bool',
            ],
            $signature,
        );
    }

    public function testTypesSpansACallDefaultAndNestedArray(): void
    {
        // Neither the ")" in foo(1) nor the nested "]" may end the scan.
        $signature = $this->propsResolver->types(
            "@props(['a' => foo(1), 'nested' => ['x' => 1], 'label' => 'hi'])\n<div>{{ \$slot }}</div>",
        );

        $this->assertSame(
            [
                'a' => 'mixed',
                'nested' => 'array',
                'label' => 'string',
            ],
            $signature,
        );
    }

    public function testTypesIsNullWithoutPropsDirective(): void
    {
        $this->assertNull($this->propsResolver->types('<div>{{ $slot }}</div>'));
    }

    public function testPropsInsideACommentAreIgnored(): void
    {
        $this->assertNull(
            $this->propsResolver->types("{{-- @props(['type' => 'info']) --}}\n<div>{{ \$slot }}</div>"),
        );
    }

    public function testPropsInsideVerbatimAreIgnored(): void
    {
        $this->assertNull(
            $this->propsResolver->types("@verbatim\n@props(['type' => 'info'])\n@endverbatim"),
        );
    }

    public function testRealPropsWinOverACommentedDeclaration(): void
    {
        $signature = $this->propsResolver->types(
            "{{-- @props(['stale' => 1]) --}}\n@props(['type' => 'info'])",
        );

        $this->assertSame([
            'type' => 'string',
        ], $signature);
    }

    public function testNamesWithDefaultLeavesOutRequiredProps(): void
    {
        $content = "@props(['type' => 'info', 'title', 'icon' => null])";

        $this->assertSame(['type', 'icon'], $this->propsResolver->namesWithDefault($content));
    }

    public function testAwareNamesIncludeThoseWithAndWithoutDefault(): void
    {
        $content = "@aware(['color', 'size' => 'md'])\n@props(['title'])";

        $this->assertSame(['color', 'size'], $this->propsResolver->awareNames($content));
        $this->assertSame([], $this->propsResolver->awareNames("@props(['title'])"));
    }

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../config/extension.neon'];
    }
}
