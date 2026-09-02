<?php

declare(strict_types=1);

namespace Bladestan\Tests\Rules;

use Bladestan\Rules\TemplateCompilationErrorRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<TemplateCompilationErrorRule>
 */
final class TemplateCompilationErrorRuleTest extends RuleTestCase
{
    private const SKELETON_VIEWS = __DIR__ . '/../skeleton/resources/views';

    public function testReportsATemplateThatCannotBeCompiled(): void
    {
        // Without this rule the template would read as clean.
        $this->analyse([self::SKELETON_VIEWS . '/compile-error.blade.php'], [
            ['View [compile-error.blade.php] contains syntax errors.', 1],
        ]);
    }

    public function testReportsEveryFailureCollectedForOneTemplate(): void
    {
        $this->analyse([self::SKELETON_VIEWS . '/duplicate-signature.blade.php'], [
            [
                'Multiple @bladestan-signature docblocks found; a template may declare only one. '
                    . 'The first is used and the rest are ignored. Remove the extra blocks.',
                1,
            ],
        ]);
    }

    public function testReportsSignatureTagsThatDeclareNothingUsable(): void
    {
        $this->analyse([self::SKELETON_VIEWS . '/unreadable-signature.blade.php'], [
            ['The signature contains "@var string", which declares no variable. Write it as "@var Type $name".', 1],
            ['The signature contains "@var $title string", which declares no variable. Write it as "@var Type $name".', 1],
            ['The signature declares $count as int<10, 5>, which contains an unresolvable type.', 1],
        ]);
    }

    public function testATemplateThatCompilesCleanlyProducesNothing(): void
    {
        $this->analyse([self::SKELETON_VIEWS . '/signed-template.blade.php'], []);
    }

    public function testPhpFilesAreIgnored(): void
    {
        $this->analyse([__DIR__ . '/Fixture/view-call-site-correct.php'], []);
    }

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/config/configured_extension.neon'];
    }

    protected function getRule(): Rule
    {
        return new TemplateCompilationErrorRule();
    }
}
