<?php

declare(strict_types=1);

namespace Bladestan\Tests\Rules;

use Bladestan\Rules\ViewCallSiteRule;
use Iterator;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @extends RuleTestCase<ViewCallSiteRule>
 */
final class ViewCallSiteRuleTest extends RuleTestCase
{
    private const UNRESOLVED_DATA_TIP = 'Pass the variables by name where the view is created, or type the data as an array shape, such as array{title: string}.';

    /**
     * @param list<array{0: string, 1: int, 2?: string|null}> $expectedErrorsWithLines
     */
    #[DataProvider('provideData')]
    public function testRule(string $analysedFile, array $expectedErrorsWithLines): void
    {
        $this->analyse([$analysedFile], $expectedErrorsWithLines);
    }

    public function testFacadeAlias(): void
    {
        self::getContainer();
        // PHPStan finds these itself, but its test case only once they are loaded.
        foreach (['View', 'Mail', 'Response'] as $alias) {
            $this->assertTrue(class_exists($alias));
        }

        $message = 'Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.';

        $this->analyse(
            [__DIR__ . '/Fixture/view-call-site-facade-alias.php'],
            [[$message, 7], [$message, 8], [$message, 9], [$message, 10]],
        );
    }

    public static function provideData(): Iterator
    {
        yield [__DIR__ . '/Fixture/view-call-site-correct.php', []];

        // An @include in a template, reported on its template line.
        yield [__DIR__ . '/../skeleton/resources/views/include-with-wrong-type.blade.php', [
            ['Template signed-template expects parameter $title of type string, but int given.', 10],
        ]];

        // Defaults, @aware, slots and snake case attributes all count as provided.
        yield [__DIR__ . '/../skeleton/resources/views/component-call-sites.blade.php', [
            ['Template components.signed-card expects parameter $title of type string, but int given.', 2],
            ['Template components.signed-card expects parameter $size of type string, but int given.', 3],
            ['Template components.signed-card requires parameter $footer of type \Illuminate\View\ComponentSlot, but it was not provided.', 3],
            ['Template components.signed-card requires parameter $title of type string, but it was not provided.', 4],
            ['Template components.signed-card requires parameter $footer of type \Illuminate\View\ComponentSlot, but it was not provided.', 5],
            [
                'Template components.signed-card requires parameters $title, $user_id, $footer, but the data passed to it cannot be fully determined.',
                6,
                self::UNRESOLVED_DATA_TIP,
            ],
        ]];

        yield [__DIR__ . '/Fixture/view-call-site-shared-unresolved.php', [
            ['Template context.shared-wrong-type-unresolved requires parameter $errors, but the data passed to it cannot be fully determined.', 8, self::UNRESOLVED_DATA_TIP],
        ]];

        yield [__DIR__ . '/Fixture/view-call-site-wrong-type.php', [
            ['Template signed-template expects parameter $title of type string, but int given.', 9],
        ]];

        yield [__DIR__ . '/Fixture/view-call-site-missing-param.php', [
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 9],
        ]];

        yield [__DIR__ . '/Fixture/view-call-site-no-signature.php', []];

        // Accepted below checkExplicitMixed (level 9), like any function argument.
        yield [__DIR__ . '/Fixture/view-call-site-mixed-param.php', []];

        // A controller's public properties do not reach the view.
        yield [__DIR__ . '/Fixture/view-call-site-controller-property.php', [
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 19],
        ]];

        // $siteName is required by the layout.
        yield [__DIR__ . '/Fixture/view-call-site-extends-missing-parent-param.php', [
            ['Template extends-template requires parameter $siteName of type string, but it was not provided.', 11],
        ]];

        yield [__DIR__ . '/Fixture/view-call-site-mailable-content.php', [
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 14],
        ]];

        // View factory and mailable methods. renderEach passes $key and the
        // item, which satisfies render-each-item.
        yield [__DIR__ . '/Fixture/view-call-site-view-methods.php', [
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 14],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 20],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 26],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 32],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 45],
        ]];

        // A missing layout is reported by TemplateSignatureMergeRule, not at
        // the call site.
        yield [__DIR__ . '/Fixture/view-call-site-extends-missing-layout.php', []];

        // Blade forwards the child's scope to the layout, so the layout's contract applies without a signature too.
        yield [__DIR__ . '/Fixture/view-call-site-unsigned-extends.php', [
            [
                'Template unsigned-extends-template requires parameter $siteName of type string, but it was not provided.',
                12,
            ],
        ]];

        // One bad type must not abort the run, or the wrong type for $title would be missed.
        yield [__DIR__ . '/Fixture/view-call-site-invalid-signature-type.php', [
            [
                'Template invalid-signature-type declares $items as \Illuminate\Pagination\LengthAwarePaginator<int, TModel (class \App\Foo, argument)>, which is not a valid PHPDoc type.',
                16,
            ],
            ['Template invalid-signature-type expects parameter $title of type string, but int given.', 16],
        ]];

        yield [__DIR__ . '/Fixture/view-call-site-unresolvable-data.php', [
            ['Template signed-template requires parameters $title, $user, but the data passed to it cannot be fully determined.', 16, self::UNRESOLVED_DATA_TIP],
        ]];

        // $user may be absent at runtime.
        yield [__DIR__ . '/Fixture/view-call-site-optional-key.php', [
            ['Template signed-template requires parameter $user of type \App\Models\User, but it is only provided conditionally.', 19],
        ]];

        // Unreadable data counts as unresolved, not as nothing passed.
        yield [__DIR__ . '/Fixture/view-call-site-with-unresolved.php', [
            ['Template signed-template requires parameters $title, $user, but the data passed to it cannot be fully determined.', 19, self::UNRESOLVED_DATA_TIP],
            ['Template signed-template requires parameters $title, $user, but the data passed to it cannot be fully determined.', 28, self::UNRESOLVED_DATA_TIP],
        ]];

        yield [__DIR__ . '/Fixture/view-call-site-with-chain.php', [
            ['Template signed-template expects parameter $title of type string, but int given.', 24],
        ]];

        yield [__DIR__ . '/Fixture/view-call-site-with-variable-chain.php', []];

        // A variable belongs to its function: a ->with() on a $view elsewhere
        // says nothing about this one.
        // Nor is it known whether a closure that captures it runs.
        yield [__DIR__ . '/Fixture/view-call-site-with-other-scope.php', [
            ['Template signed-template requires parameter $title, but the data passed to it cannot be fully determined.', 31, self::UNRESOLVED_DATA_TIP],
            ['Template signed-template requires parameter $title, but the data passed to it cannot be fully determined.', 44, self::UNRESOLVED_DATA_TIP],
        ]];

        // Each return needs the data by itself.
        yield [__DIR__ . '/Fixture/view-call-site-with-return.php', [
            ['Template signed-template requires parameter $user of type \App\Models\User, but it is only provided conditionally.', 16],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it is only provided conditionally.', 54],
        ]];

        // Later candidates are never rendered, except that the last is the fallback.
        yield [__DIR__ . '/Fixture/view-call-site-first-existing.php', [
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 11],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 21],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 26],
        ]];

        yield [__DIR__ . '/Fixture/view-call-site-extends-before-signature.php', [
            ['Template context.extends-first requires parameter $heading of type string, but it was not provided.', 9],
        ]];

        yield [__DIR__ . '/Fixture/view-call-site-reserved-names.php', [
            ['Template context.shared-wrong-type expects parameter $errors of type string, but Illuminate\Support\ViewErrorBag given by the data shared with every view.', 13],
            ['Template context.component-only requires parameter $slot of type \Illuminate\View\ComponentSlot, but it was not provided.', 14],
            ['Template context.component-only requires parameter $attributes of type \Illuminate\View\ComponentAttributeBag, but it was not provided.', 14],
            ['Template context.component-only requires parameter $componentName of type string, but it was not provided.', 14],
            ['Template context.loop requires parameter $loop of type \stdClass, but it was not provided.', 15],
        ]];

        // Blade sets $loop back to that of the outer loop, here null.
        yield [__DIR__ . '/../skeleton/resources/views/context/loop-include.blade.php', [
            ['Template context.loop-wrong-type expects parameter $loop of type string, but Bladestan\ValueObject\Loop given by the surrounding scope.', 3],
            ['Template context.loop expects parameter $loop of type \stdClass, but null given by the surrounding scope.', 5],
        ]];

        // A layout's composer does not reach the child.
        yield [__DIR__ . '/Fixture/view-call-site-composer.php', [
            ['Template context.composed-wrong-type expects parameter $fromComposer of type int, but string given by a view composer.', 11],
            ['Template context.composed-child-needs-layout-data requires parameter $fromLayoutComposer of type string, but it was not provided.', 13],
            ['Template context.composed-failing requires parameter $fromComposer, but the data passed to it cannot be fully determined.', 14, self::UNRESOLVED_DATA_TIP],
        ]];

        yield [__DIR__ . '/../skeleton/resources/views/context/composed-include.blade.php', [
            ['Template context.composed-wrong-type expects parameter $fromComposer of type int, but string given by a view composer.', 2],
        ]];

        // Only the view a component renders as gets its properties.
        yield [__DIR__ . '/Fixture/view-call-site-component-view.php', [
            ['Template signed-template requires parameter $title of type string, but it was not provided.', 54],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 54],
            ['Template signed-template requires parameters $title, $user, but the data passed to it cannot be fully determined.', 55, self::UNRESOLVED_DATA_TIP],
            ['Template signed-template requires parameters $title, $user, but the data passed to it cannot be fully determined.', 70, self::UNRESOLVED_DATA_TIP],
            ['Template signed-template requires parameter $title of type string, but it was not provided.', 87],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 87],
        ]];

        yield [__DIR__ . '/Fixture/view-call-site-view-names.php', [
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 21],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 27],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 32],
            ['Template flash-message requires parameter $message of type string, but it was not provided.', 32],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 42],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 47],
            ['Template signed-template requires parameter $title of type string, but it was not provided.', 52],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 52],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 57],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 58],
            ['Template flash-message requires parameter $message of type string, but it was not provided.', 63],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 69],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 74],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 75],
            ['Template signed-template expects parameter $title of type string, but int given.', 82],
        ]];

        yield [__DIR__ . '/Fixture/view-call-site-known-data.php', [
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 16],
            ['Template signed-template requires parameters $title, $user, but the data passed to it cannot be fully determined.', 24, self::UNRESOLVED_DATA_TIP],
            ['Template signed-template requires parameters $title, $user, but the data passed to it cannot be fully determined.', 25, self::UNRESOLVED_DATA_TIP],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 30],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 35],
            ['Template signed-template requires parameters $title, $user, but the data passed to it cannot be fully determined.', 43, self::UNRESOLVED_DATA_TIP],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 48],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 54],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 59],
            ['Template signed-template requires parameters $title, $user, but the data passed to it cannot be fully determined.', 66, self::UNRESOLVED_DATA_TIP],
        ]];

        // A variable set on only some paths may be absent at runtime.
        yield [__DIR__ . '/Fixture/view-call-site-with-conditional.php', [
            ['Template signed-template requires parameter $user of type \App\Models\User, but it is only provided conditionally.', 15],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it is only provided conditionally.', 23],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it is only provided conditionally.', 29],
        ]];

        // Only what every possible shape or name passes is certain.
        yield [__DIR__ . '/Fixture/view-call-site-one-of-several.php', [
            ['Template signed-template requires parameter $user of type \App\Models\User, but it is only provided conditionally.', 16],
            ['Template signed-template expects parameter $title of type string, but int|string given.', 24],
            ['Template signed-template expects parameter $title of type string, but App\Models\User|string given.', 32],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it is only provided conditionally.', 32],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it is only provided conditionally.', 48],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it is only provided conditionally.', 56],
        ]];

        yield [__DIR__ . '/Fixture/view-call-site-merge-data.php', [
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 17],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 27],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 35],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 42],
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 43],
        ]];

        yield [__DIR__ . '/../skeleton/resources/views/include-first-variable.blade.php', [
            ['Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.', 9],
        ]];

        // Reported only when the option is on.
        yield [__DIR__ . '/Fixture/view-call-site-unresolved-view-name.php', []];
        yield [__DIR__ . '/Fixture/view-call-site-route-parameters.php', []];

        // Unlike a controller's, a mailable's public properties reach the view.
        yield [__DIR__ . '/Fixture/view-call-site-mailable-content-property.php', []];

        // $message is an ordinary variable outside mail views.
        yield [__DIR__ . '/Fixture/view-call-site-message.php', [
            ['Template flash-message requires parameter $message of type string, but it was not provided.', 15],
            ['Template flash-message expects parameter $message of type string, but Illuminate\Mail\Message given.', 26],
            ['Template flash-message expects parameter $message of type string, but Illuminate\Mail\Message given.', 31],
        ]];

        // Scope forwarding (compiled @include): variables in the surrounding
        // scope satisfy the signature, with their types still validated.
        yield [__DIR__ . '/Fixture/view-call-site-scope-forwarding.php', [
            [
                'Template signed-template expects parameter $title of type string, but int given by the surrounding scope.',
                26,
            ],
            [
                'Template signed-template requires parameter $user of type \App\Models\User, but it was not provided.',
                30,
            ],
            ['Template signed-template requires parameter $title of type string, but it was not provided.', 36],
        ]];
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
        return self::getContainer()->getByType(ViewCallSiteRule::class);
    }
}
