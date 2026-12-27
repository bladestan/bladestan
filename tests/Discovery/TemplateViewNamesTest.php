<?php

declare(strict_types=1);

namespace Bladestan\Tests\Discovery;

use Bladestan\Discovery\TemplateDiscovery;
use PhpParser\Node\Stmt;
use PHPStan\Testing\PHPStanTestCase;

/**
 * The names a template is discovered under, and what they put in its scope once
 * it is compiled through the parser PHPStan uses.
 */
final class TemplateViewNamesTest extends PHPStanTestCase
{
    private const VIEWS = __DIR__ . '/../skeleton/resources/views/';

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../Rules/config/configured_extension.neon'];
    }

    public function testATemplateReachableThroughANamespaceKeepsItsPlainName(): void
    {
        $viewNames = (new TemplateDiscovery())->discoverViewNames();

        $this->assertSame(
            ['layouts::composed', 'layouts.composed'],
            $viewNames[$this->view('layouts/composed.blade.php')] ?? [],
        );
        $this->assertSame(['signed-template'], $viewNames[$this->view('signed-template.blade.php')] ?? []);
    }

    public function testAComposerForThePlainNameAppliesToANamespacedTemplate(): void
    {
        $this->assertStringContainsString("'text' \$composedForLayout", $this->docCommentsOf('layouts/composed.blade.php'));
    }

    public function testATemplateInAnAnonymousComponentPathIsAComponent(): void
    {
        $docComments = $this->docCommentsOf('ui/badge.blade.php');

        $this->assertStringContainsString('ComponentSlot $slot', $docComments);
        $this->assertStringContainsString('ComponentAttributeBag $attributes', $docComments);
    }

    public function testAPublishedPackageViewIsCompiled(): void
    {
        $statements = self::getParser()->parseFile($this->view('vendor/pager/links.blade.php'));

        $this->assertNotSame([], $statements);
    }

    private function docCommentsOf(string $template): string
    {
        $statements = array_values(self::getParser()->parseFile($this->view($template)));

        return implode("\n", array_merge(...array_map(
            static fn (Stmt $stmt): array => array_map(strval(...), $stmt->getComments()),
            $statements,
        )));
    }

    private function view(string $relativePath): string
    {
        return (realpath(self::VIEWS) ?: self::VIEWS) . '/' . $relativePath;
    }
}
