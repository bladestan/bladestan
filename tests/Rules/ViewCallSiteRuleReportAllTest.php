<?php

declare(strict_types=1);

namespace Bladestan\Tests\Rules;

use Bladestan\Rules\ViewCallSiteRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ViewCallSiteRule>
 */
final class ViewCallSiteRuleReportAllTest extends RuleTestCase
{
    public function testUnresolvedViewName(): void
    {
        $message = 'Cannot determine which view is rendered, so the data passed to it is not checked.';
        $tip = "Use a literal name, or a type that lists the possible names, such as 'a'|'b'.";

        $this->analyse([__DIR__ . '/Fixture/view-call-site-unresolved-view-name.php'], [
            [$message, 20, $tip],
            [$message, 21, $tip],
            [$message, 22, $tip],
            [$message, 23, $tip],
            [$message, 24, $tip],
        ]);
    }

    public function testRouteParameters(): void
    {
        $message = 'Template signed-template requires parameter $user of type \App\Models\User, but neither the data nor the URI of the route provides it.';

        // An optional parameter may be absent.
        $this->analyse([__DIR__ . '/Fixture/view-call-site-route-parameters.php'], [[$message, 9], [$message, 12]]);
    }

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/config/unresolved_all.neon'];
    }

    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(ViewCallSiteRule::class);
    }
}
