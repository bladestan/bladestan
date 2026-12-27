<?php

declare(strict_types=1);

namespace Bladestan\Tests\Rules;

use Bladestan\Rules\ViewCallSiteRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ViewCallSiteRule>
 */
final class ViewCallSiteRuleReportNoneTest extends RuleTestCase
{
    public function testUnresolvedData(): void
    {
        $this->analyse([
            __DIR__ . '/Fixture/view-call-site-unresolvable-data.php',
            __DIR__ . '/Fixture/view-call-site-with-unresolved.php',
        ], []);
    }

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/config/unresolved_none.neon'];
    }

    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(ViewCallSiteRule::class);
    }
}
