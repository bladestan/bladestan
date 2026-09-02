<?php

declare(strict_types=1);

namespace Bladestan\Tests\PhpParser;

use Bladestan\PhpParser\BladeTemplateParser;
use PhpParser\Node\Stmt;
use PHPStan\Testing\PHPStanTestCase;

final class BladeTemplateParserTest extends PHPStanTestCase
{
    private const SKELETON_VIEWS = __DIR__ . '/../skeleton/resources/views';

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../Rules/config/configured_extension.neon'];
    }

    public function testTheParserIsRegisteredInPlaceOfPHPStansOwn(): void
    {
        // The other tests rely on this to exercise the shipped wiring.
        $this->assertInstanceOf(
            BladeTemplateParser::class,
            self::getContainer()->getService('pathRoutingParser'),
        );
    }

    public function testTemplateStatementsCarryTemplateLineNumbers(): void
    {
        // $title and $user->email are on template lines 9 and 10, but elsewhere in the compiled PHP.
        $statements = $this->parseTemplate('signed-template.blade.php');

        $this->assertSame([9, 10], array_map(
            static fn (Stmt $stmt): int => $stmt->getStartLine(),
            $statements,
        ));
    }

    public function testACleanTemplateRecordsNoCompilationFailure(): void
    {
        $statements = $this->parseTemplate('signed-template.blade.php');

        $this->assertSame([], $statements[0]->getAttribute(BladeTemplateParser::COMPILATION_ERRORS_ATTRIBUTE));
    }

    public function testATemplateThatCannotCompileStillCarriesItsFailure(): void
    {
        // Without the recorded failure the template would read as clean.
        $statements = $this->parseTemplate('compile-error.blade.php');

        $this->assertSame(
            [[
                'message' => 'View [compile-error.blade.php] contains syntax errors.',
                'identifier' => 'bladestan.parsing',
            ]],
            $statements[0]->getAttribute(BladeTemplateParser::COMPILATION_ERRORS_ATTRIBUTE),
        );
    }

    public function testInlineIgnoreCommentsInATemplateAreDiscarded(): void
    {
        // They cannot be mapped to template lines reliably, so they must have
        // no effect.
        $statements = $this->parseTemplate('inline-ignore-comments.blade.php');

        $this->assertSame([], $statements[0]->getAttribute('linesToIgnore'));
        $this->assertSame([], $statements[0]->getAttribute('linesToIgnoreParseErrors'));
    }

    public function testPlainPhpFilesAreLeftToPHPStansOwnRouting(): void
    {
        $statements = self::getParser()->parseFile(__DIR__ . '/../Rules/Fixture/view-call-site-correct.php');

        $this->assertNotSame([], $statements);
        $this->assertNull($statements[0]->getAttribute(BladeTemplateParser::COMPILATION_ERRORS_ATTRIBUTE));
    }

    /**
     * @return list<Stmt>
     */
    private function parseTemplate(string $fileName): array
    {
        $filePath = realpath(self::SKELETON_VIEWS . '/' . $fileName);
        self::assertIsString($filePath);

        $statements = array_values(self::getParser()->parseFile($filePath));
        self::assertNotSame([], $statements);

        return $statements;
    }
}
