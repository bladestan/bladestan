<?php

declare(strict_types=1);

namespace Bladestan\Tests\Console\Extraction;

use App\Enums\Partial;
use App\Models\User;
use Bladestan\Console\Extraction\TemplateFreeVariableCollector;
use Bladestan\Console\Extraction\ViewDataCollector;
use Bladestan\Console\Extraction\ViewSignatureCollectedDataRule;
use PhpParser\Node;
use PHPStan\Collectors\Collector;
use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ViewSignatureCollectedDataRule>
 */
final class ViewSignatureCollectedDataRuleTest extends RuleTestCase
{
    private const SKELETON_VIEWS = __DIR__ . '/../../skeleton/resources/views';

    public function testHarvestsAndMergesRenderSites(): void
    {
        $signatures = $this->harvestSignatures(__DIR__ . '/Fixture/render-sites.php');

        $this->assertArrayHasKey('signed-template', $signatures);

        $signature = $signatures['signed-template'];
        self::assertStringEndsWith('resources/views/signed-template.blade.php', $signature['template']);
        // $title is passed as string and int by the two sites; $user by only
        // one, so it is made nullable.
        self::assertSame(
            [
                'title' => 'int|string',
                'user' => '\App\Models\User|null',
            ],
            $signature['variables'],
        );

        // Bladestan must accept the signatures it generates.
        $typeStringResolver = self::getContainer()->getByType(TypeStringResolver::class);
        foreach ($signature['variables'] as $type) {
            $typeStringResolver->resolve($type);
        }

        $this->addToAssertionCount(1);
    }

    public function testMixedNeverWidensAConcreteType(): void
    {
        $signatures = $this->harvestSignatures(__DIR__ . '/Fixture/render-sites.php');

        // PHPStan would collapse User|mixed to mixed, which checks nothing.
        $this->assertArrayHasKey('bar', $signatures);
        self::assertSame(
            [
                'thing' => '\\' . User::class,
            ],
            $signatures['bar']['variables'],
        );
    }

    public function testUnionsGenericTypesAtTheTopLevelOnly(): void
    {
        $signatures = $this->harvestSignatures(__DIR__ . '/Fixture/render-sites.php');

        // Splitting on every `|` would corrupt the unions inside the generics.
        $this->assertArrayHasKey('static_content', $signatures);

        $type = $signatures['static_content']['variables']['items'];
        self::assertStringContainsString('array<int, \App\Models\User|int>', $type);
        self::assertStringContainsString('\Illuminate\Support\Collection<int, int|string>', $type);

        self::getContainer()->getByType(TypeStringResolver::class)->resolve($type);
        $this->addToAssertionCount(1);
    }

    public function testMakesAVariableOnlySomeShapesPassNullable(): void
    {
        $signatures = $this->harvestSignatures(__DIR__ . '/Fixture/conditional-variable.php');

        $this->assertArrayHasKey('signed-template', $signatures);
        self::assertSame(
            [
                'title' => 'string',
                'user' => '\App\Models\User|null',
            ],
            $signatures['signed-template']['variables'],
        );
    }

    public function testExcludesBladeInjectedInternalsFromHarvestedVariables(): void
    {
        // The matcher adds the component's `slot` to this call site, but the
        // template gets it anyway, so it does not belong in a signature.
        $signatures = $this->harvestSignatures(
            __DIR__ . '/../../skeleton/app/View/Components/BackedComponent.php',
        );

        $this->assertArrayHasKey('components.component', $signatures);
        self::assertSame(
            ['a', 'b', 'c', 'panelClass'],
            array_keys($signatures['components.component']['variables']),
        );
    }

    public function testTypesScopeForwardedIncludePartial(): void
    {
        // The partial reads $greeting from the forwarded scope. It does not
        // read $unrelated.
        $signatures = $this->harvestSignatures(
            self::SKELETON_VIEWS . '/include-greeting.blade.php',
            self::SKELETON_VIEWS . '/partials/greeting.blade.php',
        );

        $this->assertArrayHasKey('partials.greeting', $signatures);
        self::assertSame([
            'greeting' => 'string',
        ], $signatures['partials.greeting']['variables']);
    }

    public function testRefreshesTheTypesASignedPartialDeclares(): void
    {
        // Once signed, the partial reads nothing undefined, so its declaration
        // is what says which forwarded variables it takes.
        $signatures = $this->harvestSignatures(
            self::SKELETON_VIEWS . '/include-greeting.blade.php',
            self::SKELETON_VIEWS . '/partials/signed-greeting.blade.php',
        );

        $this->assertArrayHasKey('partials.signed-greeting', $signatures);
        self::assertSame([
            'greeting' => 'string',
        ], $signatures['partials.signed-greeting']['variables']);
    }

    public function testHarvestsMessageOnlyWhereTheCallerPassesIt(): void
    {
        // One site passes nothing, one a string. The mail and the notification
        // pass nothing either: Laravel supplies their $message, and what
        // configures the mail (its subject, recipients) is not view data.
        $signatures = $this->harvestSignatures(__DIR__ . '/../../Rules/Fixture/view-call-site-message.php');

        $this->assertArrayHasKey('flash-message', $signatures);
        self::assertSame([
            'message' => 'string|null',
        ], $signatures['flash-message']['variables']);
    }

    public function testHarvestsEveryViewAnInterpolatedEnumCanName(): void
    {
        $signatures = $this->harvestSignatures(__DIR__ . '/Fixture/enum-view-name.php');

        self::assertSame(['partials.filename1', 'partials.filename2'], array_keys($signatures));
        foreach ($signatures as $signature) {
            self::assertSame([
                'template' => '\\' . Partial::class,
            ], $signature['variables']);
        }
    }

    /**
     * @return array<string, array{template: string, view: string, variables: array<string, string>}>
     */
    private function harvestSignatures(string ...$files): array
    {
        $signatures = [];
        foreach ($this->gatherAnalyserErrors($files) as $error) {
            $prefix = ViewSignatureCollectedDataRule::SENTINEL . ' ';
            if (! str_starts_with($error->getMessage(), $prefix)) {
                continue;
            }

            /** @var array{template: string, view: string, variables: array<string, string>} $payload */
            $payload = json_decode(substr($error->getMessage(), strlen($prefix)), true, 512, JSON_THROW_ON_ERROR);
            $signatures[$payload['view']] = $payload;
        }

        return $signatures;
    }

    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(ViewSignatureCollectedDataRule::class);
    }

    /**
     * @return array<Collector<Node, mixed>>
     */
    protected function getCollectors(): array
    {
        return [
            self::getContainer()->getByType(ViewDataCollector::class),
            self::getContainer()->getByType(TemplateFreeVariableCollector::class),
        ];
    }

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [
            __DIR__ . '/../../Rules/config/configured_extension.neon',
            __DIR__ . '/../../../config/generate-signatures.neon',
        ];
    }
}
