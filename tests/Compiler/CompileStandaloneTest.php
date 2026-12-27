<?php

declare(strict_types=1);

namespace Bladestan\Tests\Compiler;

use Bladestan\Compiler\BladeToPHPCompiler;
use PHPStan\Testing\PHPStanTestCase;

final class CompileStandaloneTest extends PHPStanTestCase
{
    private BladeToPHPCompiler $bladeToPHPCompiler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bladeToPHPCompiler = self::getContainer()->getByType(BladeToPHPCompiler::class);
    }

    public function testEmitsSignatureVarsAndStripsSignatureBlock(): void
    {
        $compiled = $this->compileView('signed-template');

        $this->assertStringContainsString('/** @var string $title */', $compiled);
        $this->assertStringContainsString('/** @var \App\Models\User $user */', $compiled);
        $this->assertStringContainsString('echo e($title);', $compiled);
        $this->assertStringNotContainsString('@bladestan-signature', $compiled);
    }

    public function testSignatureStripKeepsOriginalTemplateLineNumbers(): void
    {
        $filePath = __DIR__ . '/../skeleton/resources/views/signed-template.blade.php';
        $this->assertFileExists($filePath);

        $lineMap = $this->bladeToPHPCompiler
            ->compileStandalone(realpath($filePath) ?: $filePath, 'signed-template')
            ->phpToTemplateLines;

        // The echoes are on template lines 9 and 10. Stripping the signature above must not shift them.
        $templateLines = array_merge(...array_map('array_values', $lineMap));
        $this->assertContains(9, $templateLines);
        $this->assertContains(10, $templateLines);
    }

    public function testImplicitFirstDocblockSignatureIsUsedAndStripped(): void
    {
        $compiled = $this->compileView('implicit-signed-template');

        $this->assertStringContainsString('/** @var string $name */', $compiled);
        $this->assertStringContainsString('/** @var int $age */', $compiled);
        // The original docblock is stripped — each @var appears exactly once
        $this->assertSame(1, substr_count($compiled, '@var string $name'));
    }

    public function testIncludeBecomesViewCallSiteInsteadOfInlining(): void
    {
        $compiled = $this->compileView('file_with_include');

        // The third argument lets scope variables satisfy the partial's signature, as they do at runtime.
        $this->assertStringContainsString(
            "view('included_view', ['foo' => 10, 'bar' => \$foo . 'bar'], get_defined_vars());",
            $compiled
        );
        // The partial is validated, not inlined.
        $this->assertStringNotContainsString('function () {', $compiled);
    }

    public function testIncludeFirstKeepsEveryCandidate(): void
    {
        $compiled = $this->compileView('first_include');

        $this->assertStringContainsString(
            "\$__env->first(['partials.override', 'included_view'], ['foo' => 10, 'bar' => 'baz'], get_defined_vars());",
            $compiled
        );
    }

    public function testIncludeWhenWithDataKeepsScopeForwarding(): void
    {
        $compiled = $this->compileView('include_when_with_data');

        // Without get_defined_vars(), variables the partial takes from the
        // scope would look missing.
        $this->assertStringContainsString(
            "view('included_view', ['foo' => 10], get_defined_vars());",
            $compiled
        );
        $this->assertStringContainsString(
            "view('included_view', ['foo' => 20], get_defined_vars());",
            $compiled
        );
    }

    public function testIncludeWithExplicitFilteredDataKeepsItAsExplicitData(): void
    {
        $compiled = $this->compileView('include_with_filtered_data');

        // The author's own array_diff_key() must not be mistaken for the one
        // Blade generates to forward the scope.
        $this->assertStringContainsString(
            "view('included_view', array_diff_key(\$all, \$except), get_defined_vars());",
            $compiled
        );
    }

    public function testUseStatementsStayInPlaceAndStringLiteralsSurvive(): void
    {
        $compiled = $this->compileView('partials.has_use');

        $this->assertStringContainsString('use My\Name\Space;', $compiled);
        // Only looks like a use statement.
        $this->assertStringContainsString("echo e('Please use App\\Foo; thanks');", $compiled);
    }

    public function testExtendsIsStrippedNotCompiledAsCallSite(): void
    {
        $compiled = $this->compileView('extends-template');

        // The layout is enforced by merging signatures. A view() call here would report its parameters as missing.
        $this->assertStringNotContainsString("view('layouts.base-layout'", $compiled);
        $this->assertStringNotContainsString('$__env->make', $compiled);
        $this->assertStringContainsString('echo e($user->email);', $compiled);
    }

    public function testComponentBodyGetsBladeInjectedScope(): void
    {
        $compiled = $this->compileView('components.alert');

        $this->assertStringContainsString('/** @var \Illuminate\View\ComponentSlot $slot */', $compiled);
        $this->assertStringContainsString('/** @var string $componentName */', $compiled);
        $this->assertStringContainsString('/** @var string $type */', $compiled);
        $this->assertStringContainsString('/** @var mixed $title */', $compiled);
        $this->assertStringContainsString('/** @var bool $dismissible */', $compiled);

        // The compiled @props only types $attributes in some Laravel versions.
        $this->assertStringContainsString('/** @var \Illuminate\View\ComponentAttributeBag $attributes */', $compiled);
    }

    public function testPropsComponentWithSignatureKeepsAttributesTyped(): void
    {
        $compiled = $this->compileView('components.signed-props');

        // The signature omits $attributes, which must be typed anyway.
        $this->assertStringContainsString('/** @var string $title */', $compiled);
        $this->assertStringContainsString('/** @var string $price */', $compiled);
        $this->assertStringContainsString('/** @var \Illuminate\View\ComponentAttributeBag $attributes */', $compiled);
    }

    public function testPropsAndAwareVariableVariableLoopsAreRemoved(): void
    {
        $compiled = $this->compileView('components.variable-variable-scope');

        // A write through a runtime name makes PHPStan widen every variable in scope to mixed.
        $this->assertStringNotContainsString('${$__key}', $compiled);
        $this->assertStringNotContainsString('${$__consumeVariable}', $compiled);
        $this->assertStringContainsString('echo e($title);', $compiled);

        // A variable variable the author wrote is still analysed.
        $this->assertStringContainsString('${$name} = $field;', $compiled);
    }

    public function testClassComponentBodyGetsReflectedMembers(): void
    {
        $compiled = $this->compileView('components.panel');

        $this->assertStringContainsString('/** @var string $heading */', $compiled);
        $this->assertStringContainsString('/** @var \Closure(): string $badge */', $compiled);
        $this->assertStringContainsString('/** @var \Illuminate\View\ComponentSlot $slot */', $compiled);
        $this->assertStringContainsString('/** @var \Illuminate\View\ComponentAttributeBag $attributes */', $compiled);
    }

    public function testBackedComponentTagWithBracketAttributeValueIsNotTruncated(): void
    {
        $compiled = $this->compileView('backed-component-with-brackets');

        // A value containing "[...] ", such as a Tailwind class, must not end
        // the regex capture early.
        $this->assertStringContainsString(
            "new App\View\Components\BackedComponent(b: 'test', panelClass: 'max-h-[80vh] flex flex-col')",
            $compiled,
        );
    }

    public function testMailComponentsArePassedByName(): void
    {
        $compiled = $this->compileView('mail-components');

        $this->assertStringContainsString("AnonymousComponent(view: 'mail::message', data: [])", $compiled);
        $this->assertStringContainsString("AnonymousComponent(view: 'mail::button', data: [", $compiled);
        $this->assertStringNotContainsString('->make(', $compiled);
    }

    public function testLivewireComponentBodyGetsInstanceScope(): void
    {
        $compiled = $this->compileView('livewire.wired-component');

        $this->assertStringContainsString('/** @var \App\Livewire\WiredComponent $this */', $compiled);
        $this->assertStringContainsString('/** @var \App\Livewire\WiredComponent $__livewire */', $compiled);
        $this->assertStringContainsString('/** @var string $c */', $compiled);
    }

    public function testDeclaredComponentClassGivesAViewItsComponentScope(): void
    {
        // notices.banner is rendered by App\View\Components\Notice, which no
        // naming convention leads to; the signature names it instead.
        $compiled = $this->compileView('notices.banner');

        $this->assertStringContainsString('/** @var string $message */', $compiled);
        $this->assertStringContainsString('/** @var \Closure(): int $level */', $compiled);
        $this->assertStringContainsString('/** @var \Illuminate\View\ComponentSlot $slot */', $compiled);
        $this->assertStringContainsString('/** @var \Illuminate\View\ComponentAttributeBag $attributes */', $compiled);
        $this->assertStringNotContainsString('@bladestan-component', $compiled);
    }

    public function testDeclaredLivewireThisGivesTheWholeLivewireScope(): void
    {
        // A Livewire view outside livewire.* gets the instance under every name
        // Livewire exposes it as, plus its public properties, not just $this.
        $compiled = $this->compileView('wired.panel');

        $this->assertSame(1, substr_count($compiled, '@var \App\Livewire\WiredComponent $this'));
        $this->assertStringContainsString('/** @var \App\Livewire\WiredComponent $_instance */', $compiled);
        $this->assertStringContainsString('/** @var \App\Livewire\WiredComponent $__livewire */', $compiled);
        $this->assertStringContainsString('/** @var string $c */', $compiled);
        $this->assertStringContainsString('/** @var int $accountId */', $compiled);
    }

    public function testLivewireTagKebabCaseAttributesAreCamelized(): void
    {
        $compiled = $this->compileView('livewire-with-kebab-attributes');

        // Livewire compiles kebab-case tag attributes to kebab-case array keys
        // as-is and camelizes them at mount(); property assignment must match.
        $this->assertStringContainsString('$component->accountId = $b;', $compiled);
        $this->assertStringContainsString("\$component->scopeType = 'account';", $compiled);
    }

    public function testLivewireTagReservedParamsAreNotAssignedAsProperties(): void
    {
        $compiled = $this->compileView('livewire-with-reserved-params');

        // lazy / defer configure the tag and are set apart by Livewire before
        // it maps the rest onto the component, so they are not properties.
        $this->assertStringNotContainsString('$component->lazy', $compiled);
        $this->assertStringNotContainsString('$component->defer', $compiled);
        $this->assertSame(3, substr_count($compiled, '$component->mount(b: $b);'));
    }

    public function testAliasedLivewireTagUsesTheRegisteredClass(): void
    {
        $compiled = $this->compileView('livewire-aliased-component');

        // Registered explicitly as AliasedWidget, outside
        // livewire.class_namespace.
        $this->assertStringContainsString('$component = new App\Contexts\Widgets\AliasedWidget();', $compiled);
        $this->assertStringContainsString('$component->mount(sourceId: $b);', $compiled);
        $this->assertStringContainsString("\$component->label = 'cart';", $compiled);
    }

    public function testLivewireNameIsReadHoweverItIsWritten(): void
    {
        $compiled = $this->compileView('livewire-literal-names');

        $this->assertSame(2, substr_count($compiled, '$component = new App\Livewire\WiredComponent();'));
        $this->assertStringContainsString('$component->mount(b: 1);', $compiled);
    }

    public function testDynamicLivewireComponentKeepsItsArguments(): void
    {
        $compiled = $this->compileView('livewire-dynamic-component');

        // Otherwise an undefined variable among them would go unnoticed.
        $this->assertStringContainsString("[\$__name, \$__params] = [\$dynamicName, ['b' => \$b]];", $compiled);
        $this->assertStringNotContainsString('$component = new', $compiled);
    }

    public function testNonComponentTemplateGetsNoComponentScope(): void
    {
        $compiled = $this->compileView('signed-template');

        $this->assertStringNotContainsString('$slot', $compiled);
        $this->assertStringNotContainsString('$componentName', $compiled);
    }

    public function testCompileFailureIsRecordedAsAnError(): void
    {
        $filePath = __DIR__ . '/../skeleton/resources/views/broken-heredoc.blade.php';
        $this->assertFileExists($filePath);

        $phpFileContentsWithLineMap = $this->bladeToPHPCompiler->compileStandalone(realpath($filePath) ?: $filePath, 'broken-heredoc');

        $this->assertNotSame([], $phpFileContentsWithLineMap->errors);
        $this->assertSame('bladestan.parsing', $phpFileContentsWithLineMap->errors[0][1]);
    }

    public function testMultipleSignaturesAreReportedAsAnError(): void
    {
        $filePath = __DIR__ . '/../skeleton/resources/views/duplicate-signature.blade.php';
        $this->assertFileExists($filePath);

        $phpFileContentsWithLineMap = $this->bladeToPHPCompiler->compileStandalone(realpath($filePath) ?: $filePath, 'duplicate-signature');

        $this->assertSame('bladestan.signature', $phpFileContentsWithLineMap->errors[0][1]);
        $this->assertStringContainsString('Multiple @bladestan-signature docblocks', $phpFileContentsWithLineMap->errors[0][0]);
    }

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../config/extension.neon'];
    }

    private function compileView(string $viewName): string
    {
        $filePath = __DIR__ . '/../skeleton/resources/views/' . str_replace('.', '/', $viewName) . '.blade.php';
        $this->assertFileExists($filePath);

        return $this->bladeToPHPCompiler->compileStandalone(realpath($filePath) ?: $filePath, $viewName)
            ->phpFileContents;
    }
}
