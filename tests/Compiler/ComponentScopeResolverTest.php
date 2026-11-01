<?php

declare(strict_types=1);

namespace Bladestan\Tests\Compiler;

use App\Contexts\Widgets\AliasedWidget;
use App\Livewire\WiredComponent;
use App\Models\User;
use App\View\Components\Listing;
use App\View\Components\Panel;
use Bladestan\Compiler\ComponentScopeResolver;
use Illuminate\View\ComponentAttributeBag;
use Illuminate\View\ComponentSlot;
use PHPStan\Testing\PHPStanTestCase;

final class ComponentScopeResolverTest extends PHPStanTestCase
{
    private ComponentScopeResolver $componentScopeResolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->componentScopeResolver = self::getContainer()->getByType(ComponentScopeResolver::class);
    }

    public function testPropsGiveTypedScopeSlotAndAttributes(): void
    {
        $scope = $this->componentScopeResolver->resolve(
            'components.alert',
            "@props(['type' => 'info', 'title', 'count' => 0, 'items' => [], 'open' => false])\n<div>{{ \$slot }}</div>",
        );

        $this->assertSame('\\' . ComponentSlot::class, $scope['slot'] ?? null);
        $this->assertSame('string', $scope['componentName'] ?? null);
        $this->assertSame('string', $scope['type'] ?? null);
        $this->assertSame('mixed', $scope['title'] ?? null);
        $this->assertSame('int', $scope['count'] ?? null);
        $this->assertSame('array', $scope['items'] ?? null);
        $this->assertSame('bool', $scope['open'] ?? null);

        // The compiled @props only types $attributes in some Laravel versions.
        $this->assertSame('\\' . ComponentAttributeBag::class, $scope['attributes'] ?? null);
    }

    public function testComponentViewWithoutPropsGetsAttributesSlotAndName(): void
    {
        $scope = $this->componentScopeResolver->resolve('components.card', '<div>{{ $slot }}</div>');

        $this->assertSame('\\' . ComponentAttributeBag::class, $scope['attributes'] ?? null);
        $this->assertSame('\\' . ComponentSlot::class, $scope['slot'] ?? null);
        $this->assertSame('string', $scope['componentName'] ?? null);
        $this->assertArrayNotHasKey('type', $scope);
    }

    public function testNonComponentViewGetsNoScope(): void
    {
        $scope = $this->componentScopeResolver->resolve('welcome', '<h1>{{ $title }}</h1>');

        $this->assertSame([], $scope);
    }

    public function testLivewireComponentViewGetsInstanceAndPublicProperties(): void
    {
        $scope = $this->componentScopeResolver->resolve('livewire.wired-component', '<div>{{ $c }} {{ $this->c }}</div>');

        $this->assertSame('\\' . WiredComponent::class, $scope['this'] ?? null);
        $this->assertSame('\\' . WiredComponent::class, $scope['_instance'] ?? null);
        $this->assertSame('\\' . WiredComponent::class, $scope['__livewire'] ?? null);
        $this->assertSame('string', $scope['c'] ?? null);
        // Livewire actions (public methods) are not view variables.
        $this->assertArrayNotHasKey('mount', $scope);
        $this->assertArrayNotHasKey('slot', $scope);
        $this->assertArrayNotHasKey('attributes', $scope);
    }

    public function testPropsAloneMarkANonConventionViewAsAComponent(): void
    {
        // A template outside the components. convention is still a component
        // when it declares @props.
        $scope = $this->componentScopeResolver->resolve('layout.card', "@props(['heading'])\n{{ \$slot }}");

        $this->assertSame('mixed', $scope['heading'] ?? null);
        $this->assertSame('\\' . ComponentSlot::class, $scope['slot'] ?? null);
    }

    public function testBackingClassPublicMembersAreInjected(): void
    {
        // components.panel resolves to App\View\Components\Panel through the
        // registered component namespace (see TestServiceProvider).
        $scope = $this->componentScopeResolver->resolve('components.panel', '<div>{{ $heading }} {{ $badge() }} {{ $slot }}</div>');

        $this->assertSame('string', $scope['heading'] ?? null);
        $this->assertSame('\Closure(): string', $scope['badge'] ?? null);
        // A method requiring an argument is not a view variable.
        $this->assertArrayNotHasKey('format', $scope);
        $this->assertArrayNotHasKey('render', $scope);
        $this->assertSame('\\' . ComponentSlot::class, $scope['slot'] ?? null);
        $this->assertSame('\\' . ComponentAttributeBag::class, $scope['attributes'] ?? null);
    }

    public function testBackingClassResolvesForAViewUnderARegisteredViewNamespace(): void
    {
        // Both the namespace and the component directory must come off the
        // name, or the class becomes App\View\Components\Components\Panel.
        $scope = $this->componentScopeResolver->resolve('skeleton::components.panel', '<div>{{ $heading }}</div>');

        $this->assertSame('string', $scope['heading'] ?? null);
        $this->assertSame('\Closure(): string', $scope['badge'] ?? null);
    }

    public function testBackingClassResolvesForAnAnonymousDirectoryRootedAtTheViewNamespace(): void
    {
        // The registered directory carries the namespace prefix itself, so the two have to be compared bare.
        $scope = $this->componentScopeResolver->resolve('rooted::components.panel', '<div>{{ $heading }}</div>');

        $this->assertSame('string', $scope['heading'] ?? null);
        $this->assertSame('\Closure(): string', $scope['badge'] ?? null);
    }

    public function testClassComponentAddressedThroughItsNamespaceAloneStillResolves(): void
    {
        $scope = $this->componentScopeResolver->resolve('skeleton::panel', '<div>{{ $heading }}</div>');

        $this->assertSame('string', $scope['heading'] ?? null);
    }

    public function testPlainViewUnderAComponentPrefixIsNotAComponent(): void
    {
        // "skeleton" is also a component namespace, but these views are outside
        // its component directory and have no class.
        $this->assertSame([], $this->componentScopeResolver->resolve('skeleton::pages.home', '<h1>{{ $title }}</h1>'));
        $this->assertSame([], $this->componentScopeResolver->resolve('rooted::pages.home', '<h1>{{ $title }}</h1>'));
    }

    public function testAnonymousComponentUnderARegisteredViewNamespaceIsAComponent(): void
    {
        // No class backs it. The anonymous directory is what makes it a component.
        $scope = $this->componentScopeResolver->resolve('skeleton::components.card', '<div>{{ $slot }}</div>');

        $this->assertSame('\\' . ComponentSlot::class, $scope['slot'] ?? null);
    }

    public function testMemberTypesComeFromPhpDoc(): void
    {
        $scope = $this->componentScopeResolver->resolve('components.listing', '<div></div>');

        $this->assertSame('list<\App\Models\User>', $scope['users'] ?? null);
        $this->assertSame('string', $scope['untypedNatively'] ?? null);
        $this->assertSame('\Closure(): (int|string)', $scope['total'] ?? null);
        // `static` would mean nothing in the template.
        $this->assertSame('\Closure(): \\' . Listing::class, $scope['fluent'] ?? null);
    }

    public function testDeclaredClassComponentWinsOverTheViewName(): void
    {
        $scope = $this->componentScopeResolver->resolve('kiosk.redirect', '<div></div>', Panel::class);

        $this->assertSame('string', $scope['heading'] ?? null);
        $this->assertSame('\\' . ComponentSlot::class, $scope['slot'] ?? null);
        $this->assertContains(Panel::class, $this->componentScopeResolver->getConsultedClasses());
        $this->assertSame([], $this->componentScopeResolver->getErrors());
    }

    public function testDeclaredLivewireClassGetsTheLivewireScope(): void
    {
        $scope = $this->componentScopeResolver->resolve('backoffice.create-channel', '<div></div>', WiredComponent::class);

        $this->assertSame('\\' . WiredComponent::class, $scope['_instance'] ?? null);
        $this->assertSame('string', $scope['c'] ?? null);
        $this->assertArrayNotHasKey('slot', $scope);
    }

    public function testDeclaredThisTypeNamingALivewireClassGetsTheLivewireScope(): void
    {
        $scope = $this->componentScopeResolver->resolve('backoffice.create-channel', '<div></div>', null, '\\' . WiredComponent::class);

        $this->assertSame('\\' . WiredComponent::class, $scope['__livewire'] ?? null);
        $this->assertSame('int', $scope['accountId'] ?? null);
    }

    public function testDeclaredThisTypeNamingAnythingElseChangesNothing(): void
    {
        $this->assertSame([], $this->componentScopeResolver->resolve('welcome', '', null, '\\' . Panel::class));
        $this->assertSame([], $this->componentScopeResolver->resolve('welcome', '', null, '?\\' . WiredComponent::class));
    }

    public function testDeclaredClassThatIsNotAComponentIsReported(): void
    {
        $scope = $this->componentScopeResolver->resolve('welcome', '<h1></h1>', User::class);

        $this->assertSame([], $scope);
        $this->assertSame(
            [['@bladestan-component names App\Models\User, which is not a Blade or Livewire component class.', 'bladestan.signature']],
            $this->componentScopeResolver->getErrors(),
        );
    }

    public function testAliasedLivewireViewGetsTheRegisteredComponentScope(): void
    {
        // Registered outside livewire.class_namespace, see TestServiceProvider.
        $scope = $this->componentScopeResolver->resolve('livewire.cart.preview', '<div>{{ $label }}</div>');

        $this->assertSame('\\' . AliasedWidget::class, $scope['this'] ?? null);
        $this->assertSame('string', $scope['label'] ?? null);
    }

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../config/extension.neon'];
    }
}
