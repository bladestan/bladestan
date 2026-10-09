# Bladestan Architecture

Bladestan is **template-centric**. Each Blade template declares the variables it expects, like a function declares its parameters. It is compiled to PHP and analysed once, on its own, and every place that renders it is checked against that declaration.

The alternative is to analyse a template at each `view()` call, with the types that call passes. That was rejected because:

- A template rendered in 50 places is analysed 50 times.
- Types from different callers mix. When one passes `true` and another `false`, neither result describes the template, and conditions are reported as always true or always false.
- Errors belong to the call rather than to the template line that has to change.
- PHPStan's result cache cannot tell what to re-analyse when a template changes.
- It needs PHPStan's internal `FileAnalyser` driven by hand, outside the normal pipeline.

## Overview

1. **Discovery.** PHPStan finds `*.blade.php` files in the user's `paths`, like any other PHP file.
2. **Parsing.** When PHPStan asks for a template's statements, `BladeTemplateParser` compiles it and returns the compiled AST with template line numbers.
3. **Analysis.** PHPStan analyses those statements with the user's own rules and level. Errors already point at the template.
4. **Call sites.** `ViewCallSiteRule` checks what each `view()` call, `@include` and other render site passes against the template's merged signature.

Everything happens in one ordinary, parallel PHPStan run. There is no pre-scan, no second pass, and nothing is written to disk.

## Handing Templates to PHPStan

`PhpParser/BladeTemplateParser` is registered in place of PHPStan's `pathRoutingParser` and wraps the original. The registration uses Nette's reset syntax (`pathRoutingParser!:`), since a plain redefinition merges with PHPStan's own arguments.

1. A file that is not a template is routed by the original parser, unchanged.
2. A template is compiled with `BladeToPHPCompiler::compileStandalone()` and parsed with `currentPhpVersionRichParser`, so the AST gets name resolution and the rich-parser visitors, exactly as a real analysed file does.
3. `TemplateLineNumberNodeVisitor` rewrites every node's `startLine`/`endLine` to the template line it came from.
4. Compilation failures and the inputs the template was compiled from ride on the first statement as node attributes. `FileNode` adopts the first statement's attributes, so `TemplateCompilationErrorRule` and `TemplateCompilationDependencyRule` read them straight off the node they are given.

**Why the parser.** Substituting a file's content at parse time is the only seam PHPStan has for this. Compiling into a separate directory listed in `paths` would give up the result cache, the dependency graph and native error paths, all of which work here because the template is itself the analysed file. The cost is that the parser services are PHPStan internals without a backwards compatibility promise. A rename fails loudly when the container is built, rather than silently skipping templates.

**What errors in template coordinates buy.** Because the line numbers are on the AST before PHPStan sees them, the error's own `file` and `line` are the template's. That reaches every consumer at once: all error formatters, `--generate-baseline`, `ignoreErrors` path and line matching, editor integrations, and CI annotations. Bladestan needs no error formatter of its own.

**Inline ignore comments do not work inside a template, on purpose.** `RichParser` records the compiled lines its ignore comments apply to, and by then a same-line ignore (which belongs to the anchor at or above it) is indistinguishable from a next-line ignore (which belongs to the anchor below). Either reading silences a template line the comment was not written for, which is worse than not supporting the feature, so the record is cleared. Config `ignoreErrors` matches on the template path and works normally.

**Installed templates are not compiled.** Templates in Composer's vendor directory cannot be annotated by the user, so errors in them are not actionable. They return no statements at all, which also keeps a `vendor` entry in `scanDirectories` from compiling every framework view. Call-site validation against them still works, because it reads the Blade source directly. Package views published to `resources/views/vendor` belong to the project and are analysed.

**Bootstrap.** `bootstrap.php` boots the Laravel application and warns when a view directory is missing from `paths`, since an extension cannot add analysed paths itself. PHPStan runs bootstrap files in every worker process, so the warning is limited to the main one. Compilation needs no such care: each worker compiles only the templates scheduled to it.

## Result Cache

PHPStan hashes the `.blade.php` source like any analysed file, so an unchanged template is a cache hit and is not even compiled. Classes the compiled output mentions, such as `new App\View\Components\Panel(...)`, are edges in PHPStan's own dependency graph. Bladestan's code and `composer.lock` are covered by PHPStan's hashing of extension files and lock files.

What PHPStan cannot see on its own is declared per file through its `DependencyTracker`: a rule states what the analysis of the current file read, and only the files that declared a value are re-analysed when it changes. A `view('welcome')` string is not a dependency edge, and a template's compiled form reads classes and application configuration through runtime reflection.

### Dependency tracking

The edges and what declares each one:

1. **PHP → template, template → partial.** `ViewCallSiteRule` declares, per call site, a value dependency on `TemplateSignatureValueExtension` for every template in the `@extends` chain (`MergedSignature::$templateFiles`). The value is a hash of that one file's `extractSignatureRelevantContent()` (signature docblock, `@extends` line, `@props`) or `missing`, keyed by absolute path, so `getValue()` needs no Laravel. A body edit leaves callers alone; a contract edit re-analyses them. It also declares `trackFileDependency()` on the files the view finder tries before the one it found (`TemplateFilePathResolver::candidateFilePathsBefore()`), or on all of them when the view is not found, so creating a missing view or a shadowing file re-analyses the caller, and the `finder` environment key (below), so a change of view paths or hints does too.
2. **Template → `@extends` parent.** `TemplateSignatureMergeRule` declares the same chain values, the candidate files of each parent lookup (`MergedSignature::$candidateFiles`, which covers a parent that does not exist yet), and the `finder` key. The template's compiled body depends only on its own signature (`compileStandalone()` strips `@extends`), so nothing else is needed.
3. **Compile-time inputs that are not the template source.** The parser has no `Scope`, so the compiler reports its inputs on `PhpFileContentsWithLineMap` (`classDependencies`, `environmentDependencies`), `BladeTemplateParser` relays them as the `bladestanCompilationDependencies` attribute on the first statement (next to the compilation errors), and `TemplateCompilationDependencyRule` (a `FileNode` rule) declares them. The relay is deliberately small so a PHPStan API letting a content provider declare inputs directly (phpstan/phpstan#15444) can replace it.
   - Classes: every backing / Livewire class `ComponentScopeResolver` looked for (existing or not, so creating one counts), and the Livewire classes `LivewireTagCompiler` reflected `mount()` from, via `trackClassDependency()`. Declaration changes re-analyse; method-body edits do not.
   - Application configuration, via `BladeEnvironmentValueExtension` keys: `compiler` (directives, conditions, precompilers, extensions, echo handlers, echo tags, component aliases/namespaces/paths; callables are described by the source text of their definition, via `BladeEnvironmentDescriber`), `shared` (the types of `View::share` data), `composer:<view>` (the types a view's composers add, through the same `ViewDataResolver` the compiler uses), and `finder` (paths, hints, extensions). Every template declares `compiler`, `shared`, `finder` and its own `composer:` key; a composer change therefore re-analyses only its view and the call sites that rely on its data.

`getValue()` runs in the main process during `ResultCacheManager::restore()`, before deferred bootstrap files, so `BladeEnvironmentValueExtension` boots the application itself through `ApplicationBooter::boot()` (an unbootable or absent application yields a fixed sentinel). Both value extensions memoise per process. Values recorded in workers travel back with the file results (`FileAnalyserResult::getValueDependencies()`), and a `.blade.php` declaring file is no different from a PHP one.

What this means in practice:

| Change | Re-analysed |
|---|---|
| Template body | That template |
| Layout signature | The layout, its children, and whatever renders them |
| Backing class declaration | The component's template (a method body edit: nothing) |
| Missing view created, or included view deleted | Whatever renders it |
| Backing class created for an anonymous component | That component's template |
| Blade directive | Every template |
| Shared data | Every template, and call sites that relied on it |
| Composer for one view | That template, and call sites that relied on its data |

Not covered: a change to a method a directive closure calls (only the closure's own source is hashed); a Livewire component newly registered under a name that already resolved to another class through the configured namespace; a change in Livewire's `class_namespace` config or the application namespace that moves which class a component view resolves to, when neither the old nor the new class changes.

## Template Compiler

`BladeToPHPCompiler::compileStandalone()` turns one template into self-contained PHP that does not depend on any particular call site.

Given `resources/views/welcome.blade.php`:
```blade
@php
/**
 * @bladestan-signature
 * @var string $name
 * @var \App\Models\User $user
 */
@endphp

<h1>Hello {{ $name }}</h1>
<p>{{ $user->email }}</p>

@if($user->isAdmin())
    <span>Admin</span>
@endif
```

the compiled PHP is:
```php
<?php

/** @var string $name */
/** @var \App\Models\User $user */
/** @var Illuminate\Support\ViewErrorBag $errors */
/** @var Illuminate\View\Factory $__env */
/** @var Illuminate\Foundation\Application $app */
/** file: resources/views/welcome.blade.php, line: 9 */
echo e($name);
/** file: resources/views/welcome.blade.php, line: 10 */
echo e($user->email);
/** file: resources/views/welcome.blade.php, line: 12 */
if ($user->isAdmin()) {
    /** file: resources/views/welcome.blade.php, line: 14 */
}
```

Each `/** file: …, line: … */` comment gives the template line of what follows. `PhpLineToTemplateLineResolver` and `TemplateLineMap` turn them into the map `BladeTemplateParser` rewrites node lines with.

The steps, in order:

1. Extract the signature, then strip its docblock, explicit or implicit. Left in, it would duplicate the `@var` declarations emitted below. Stripped blocks leave blank lines, so that line numbers stay intact.
2. Strip `@extends` (see `@include` and `@extends` below).
3. Resolve the component scope, before compiling consumes `@props`.
4. Add line comments, and compile with Laravel's own `BladeCompiler`.
5. Run the AST visitors: remove Livewire artifacts and the `@props`/`@aware` loops, delete inline HTML, add the `$loop` type, and transform `@each` and `@include`. A second traversal turns the includes into `view()` calls and adds slots to anonymous component data, since it matches what the first produces.
6. Replace compiled Livewire and component tags with plain constructor and `mount()` calls, which PHPStan checks like any other.
7. Emit `@var` declarations. The first source to declare a name wins: signature, component scope, view composers, shared data.

### `@include` and `@extends`

An `@include` is a **call site**, treated exactly like `view()`. The partial is not inlined, because then its errors would be reported once per includer, and a partial could not be analysed on its own. `TransformIncludesToViewCalls` rewrites what Blade compiles an include to:

```php
echo $__env->make('partials.header', ['title' => $title], array_diff_key(get_defined_vars(), ...))->render();
```

into:

```php
view('partials.header', ['title' => $title], get_defined_vars());
```

The resulting `view()` call is an ordinary function call in the compiled PHP. PHPStan analyses it, and `ViewCallSiteRule` validates the arguments against `partials/header.blade.php`'s merged signature — the same validation that applies to `view()` calls in PHP source files.

**Implicit scope forwarding is preserved.** Blade's 3rd argument to `$__env->make()` (`array_diff_key(get_defined_vars(), ...)`) forwards the entire parent scope to the included template. The transform normalizes it to a bare `get_defined_vars()` in `view()`'s 3rd parameter (`$mergeData`), which has the same runtime meaning. `ViewCallSiteRule` recognises the marker: for a signature variable that is not passed explicitly, a variable of the same name in the *including* scope satisfies it, and PHPStan's `Scope` provides its exact type for validation. Certainty is required (`hasVariableType()->yes()`) — at file level PHPStan reports unknown variables as maybe-defined `mixed`, which must still count as missing. Since the including template's own signature variables are emitted as `@var` docblocks in its compiled output, they are certainly-defined in scope, so a partial's dependency is satisfied by declaring it in the including template's signature — mirroring runtime exactly. The known limitation is transitive: a variable used two layers down must be declared in each intermediate template's signature.

| Blade directive | Compiled pattern | Transformed to |
|----------------|-----------------|----------------|
| `@include('name', $data)` | `echo $__env->make('name', $data, ...)->render()` | `view('name', $data, get_defined_vars());` |
| `@include('name')` | `echo $__env->make('name', array_diff_key(...))->render()` | `view('name', [], get_defined_vars());` |
| `@includeWhen(...)` | After `TransformIncludes`: `if (...) { echo $__env->make(...)->render(); }` | `if (...) { view('name', $data, get_defined_vars()); }` |
| `@includeUnless(...)` | Same as above with negated condition | Same pattern |
| `@each(...)` | After `TransformEach`: `foreach (...) { echo $__env->make(...)->render(); }` | `foreach (...) { view('name', $data); }` — no forwarding, matching runtime |
| `@include($dynamic)` | Dynamic name | `view($dynamic, ...);` — validated against every view the name's type allows, skipped when that is not a set of constant strings |
| `@includeFirst([...], $data)` | `echo $__env->first([...], $data, ...)->render()` | `$__env->first([...], $data, get_defined_vars());` |

**`@extends` is not a call site.** It has no data argument: at runtime Blade forwards the child's *entire* scope to the layout, and there is no way to make that explicit in the template. Treating it as `view('layouts.app')` would report every variable of the layout's signature as missing, in every child. Instead:

- The directive is stripped from the source before compilation. Blade compiles it to a footer call that is indistinguishable from an `@include`, so the source is the only reliable place.
- The layout's requirements are enforced at the *child's* call sites through signature merging: whoever calls `view('welcome', ...)` must satisfy the merged signature of child and layout.
- A layout that does not exist is reported on the child by `TemplateSignatureMergeRule`.

### Component body scope

A signature declares what a *caller* must pass; it says nothing about the variables Blade injects into a *component body*. A component reads `$slot`, `$attributes`, `$componentName`, and its `@props` variables, none of which any caller passes, so no signature could declare them. `ComponentScopeResolver` supplies them as `@var` during standalone compilation.

A template is treated as a component when it declares `@props`, lives in an anonymous-component directory (the `components.` convention or a registered anonymous namespace), or resolves to a backing class. A class-component namespace alone does not make a view a component: it maps tag names to classes and says nothing about the views under a view namespace that shares its prefix, so `webshop::pages.home` must not get `$slot` just because `Blade::componentNamespace(..., 'webshop')` exists. For such a template the compiler emits `@var` for `$slot` (`ComponentSlot`), `$componentName` (`string`), `$attributes` (`ComponentAttributeBag`), and each `@props` variable (typed from its default, or `mixed` when it has none). `$attributes` is declared even when the template has `@props`: Blade's compiled `@props` block also assigns it, but that shape is version-dependent, so the scope declares it directly to keep it typed in every case. The signature always wins: a variable it declares is not re-emitted, so an author can type a prop precisely and the injected fallback steps aside.

When a component view resolves to a backing class, that class's public members are injected too. A class component exposes its public properties and its zero-argument public methods (as closures) to the view via Blade's own scope merge, so the compiler reflects them and emits an `@var` for each. The class is resolved the way Laravel resolves it, through the registered class-component namespaces (`Blade::componentNamespace`) and the default `App\View\Components` convention, so the casing matches the class on disk. A view name arrives carrying whatever addresses it: a view namespace prefix (`webshop::`), the anonymous-component directory registered under that prefix (`components.`), or both, and every part has to come off before the class name is built. Stripping only the prefix doubles the directory into the class name, so a template that resolved fine stops resolving the moment a view namespace is registered for its tree. Framework methods declared on `Component` and any method that requires an argument are skipped, since Blade does not expose them. This is what lets a class component pass with no hand-written signature.

Named slots beyond the default `$slot` are contributed by the caller, so a body that reads `$buttons` needs that declared as a prop or in the signature.

**Livewire component views.** A Livewire component's view is handled the same way, with the scope Livewire gives it: `$this`, `$_instance`, and `$__livewire` are all typed as the component class, and the component's public properties are added as plain variables (public methods are Livewire actions, not view variables, and `$this->method()` resolves through the typed `$this`). Typing `$this` at file scope works because PHPStan honours a `@var` for it. The view name maps to a component name by convention (a `livewire.create-refund` view is the view of the `create-refund` component), and Livewire itself is asked what class that name stands for: `LivewireComponentClassResolver` goes through the container binding that owns Livewire's name-to-class map (the registry mechanism in Livewire 3, the finder in Livewire 4). That is the same map `<livewire:...>` tags resolve through, so a component registered under an alias, produced by a `resolveMissingComponent()` hook, or following the `Name\Index` convention is found. `livewire.class_namespace` is only Livewire's auto-discovery root, so rebuilding the class name from it names a class that does not exist for every component registered another way; it stays as the fallback for a name Livewire cannot resolve, where the resulting `class.notFound` is the useful error. A component whose `render()` returns some other view is not matched by the view-name convention; see the next paragraph.

**Components that render a differently-named view.** Both conventions map view name → class, and nothing maps a class's `render()` back to its view. Building that reverse index was rejected: it means enumerating every Blade and Livewire component class (PSR-4 directories plus Livewire's registry) and reading each `render()` for a literal view name, which misses computed names, and a `render()` body edit would not re-analyse the view because dependency tracking only follows class declarations. Instead the view's signature names the class: `@bladestan-component \Class` (Blade or Livewire), or for Livewire a `@var \Class $this`, which was already the documented way to type the instance and now brings the whole Livewire scope (`$_instance`, `$__livewire`, public properties), not just `$this`. A declared class wins over the conventions, is recorded as a consulted class for dependency tracking, and when it is not a component class a `bladestan.signature` error is reported and resolution falls back to the conventions. `SignatureExtractor::extractComponentClass()` reads the tag from the signature docblock (explicit, or an implicit leading one, which the tag alone is enough to make a signature); it is kept out of `TemplateSignature` because it shapes the body scope, not what a caller passes. The generator carries the tag over when `--force` rebuilds a signature.

## Signatures

A template's contract is a PHPDoc block with `@var` tags, marked with `@bladestan-signature`:

```blade
@php
/**
 * @bladestan-signature
 * @var string $name
 * @var \App\Models\User $user
 * @var ?\App\Models\Post $post
 */
@endphp

<h1>Hello {{ $name }}</h1>
<p>{{ $user->email }}</p>
@if($post)
    <article>{{ $post->title }}</article>
@endif
```

### Design properties

**It declares, rather than asserts.** An ordinary `@var` is the developer vouching for a type. It hides a caller that passes something else, or nothing at all, and goes stale unnoticed. In a signature the same tag is what callers are held to.

**Uses standard `@var` PHPDoc**: The actual type information lives in `@var` tags that IDEs already understand for autocomplete. PhpStorm, VS Code (Intelephense), and other editors parse these for code completion. The `@bladestan-signature` tag itself is just a marker they'll ignore — it carries no type information.

**No custom Blade directive**: We are not Blade. We don't introduce `@types` or any other Blade directive that would prescribe template format. `@bladestan-signature` is a tool annotation living in a PHP docblock, which is exactly what a static analysis tool should use.

**IDE-compatible**: Because the types live in standard `@var` tags, developers get autocomplete in their IDE and type checking from Bladestan — from the same annotation. No duplication, no conflict.

**All variables are required**: There is no "optional" concept. If a variable might not always have a value, declare it as nullable (`?Type`) and have callers pass `null` explicitly: `view('welcome', ['post' => null])`. This aligns all tools — IDE, PHPStan, Bladestan, and Blade — on the same understanding. The cost is low (callers are explicit), and it eliminates the ambiguity between "undefined" and "null" that causes bugs in non-strict code.

**One per file**: A template has exactly one `@bladestan-signature` docblock. Multiple signatures are an error.

**Trivial migration**: Many codebases already have `@var` PHPDoc in their blade files. Migration is "add one line":

```blade
@php
/**
 * @bladestan-signature          ← add this
 * @var string $name             ← already there
 * @var \App\Models\User $user   ← already there
 */
@endphp
```

### Resolution order

1. **`@bladestan-signature` docblock.** The marker can appear anywhere in the docblock (a leading description line is fine), and the `@var` tags are parsed with PHPStan's own PHPDoc parser, so closure types with `$`-named parameters and trailing descriptions read correctly.
2. **First docblock before code.** Without a marker, the first PHPDoc block before any template code (Blade comments and `@extends` aside) is treated as an implicit signature, so existing annotations count without changes.
3. **Empty signature.** Otherwise call sites of the template are not validated. An untyped template gives the analyser nothing to check, exactly like an untyped function.

The template *body* is additionally typed from sources the author does not write in the signature: a backed component's public properties and zero-argument methods (via reflection), Livewire component state, `@props` declarations (typed from their defaults), Blade's injected component scope (`$slot`, `$attributes`, …), view composer data, and shared variables. These feed the compiled output's `@var` block, not the call-site contract.

**`@props` and call sites.** `@props` types the component body and seeds `bladestan:generate-signatures` scaffolding, but is not a contract by itself. For a signed anonymous component it decides what a tag may leave out: see "Component tags" below.

There is deliberately **no inference from call sites** during analysis. It would need every call site collected before any template could be analysed, and an explicit declaration is no more than what a typed function asks for. The `bladestan:generate-signatures` command does that inference once, on demand, and writes the result down.

## Signature Merging

When a template extends another, `SignatureMerger` merges their signatures under the same variance rules as class inheritance in PHP.

### The merge model

Consider a child template extending a parent layout:

**`resources/views/welcome.blade.php`** (child):
```blade
@php
/**
 * @bladestan-signature
 * @var string $title
 * @var \App\Models\User $user
 */
@endphp

@extends('layouts.app')

@section('content')
<h1>{{ $title }}</h1>
<p>{{ $user->email }}</p>
@endsection
```

**`resources/views/layouts/app.blade.php`** (parent):
```blade
@php
/**
 * @bladestan-signature
 * @var ?string $title
 * @var string $siteName
 */
@endphp

<html>
<head><title>{{ $title ?? $siteName }}</title></head>
<body>@yield('content')</body>
</html>
```

At runtime, all variables passed to the child are available in both templates. The merged signature for `welcome` (used for call-site validation) is:

| Variable | Child | Parent | Merged |
|----------|-------|--------|--------|
| `$title` | `string` | `?string` | `string` (narrowed) |
| `$user` | `User` | — | `User` |
| `$siteName` | — | `string` | `string` |

**Each template is still analyzed independently** against its own signature. The child's code sees `string $title`, the parent's code sees `?string $title`. No code flattening, no inlining. The merge is only for call-site validation.

### Covariance rules

A child template may **narrow** a type from the parent but may not **widen** it:

- **Narrowing** (allowed): the parent declares `?string $title`, the child `string $title`. Any call site satisfying `string` also satisfies `?string`, so the parent's code works.
- **Widening** (error): the parent declares `string $title`, the child `string|int $title`. The parent's code wasn't written to handle `int`.
- **Incompatible** (error): the parent declares `string $title`, the child `int $title`. Neither is a subtype of the other.

The check is `isSuperTypeOf`, as PHPStan uses for variance in class hierarchies. The messages are Bladestan's own, so that they make sense to a template author:

> Template welcome.blade.php declares $title as ?string, but extended template app.blade.php declares it as string. Child templates may narrow types but not widen them.

The merge walks the whole `@extends` chain. It only scans the source for signatures and `@extends`, so it is cheap.

A conflict, or a layout that does not exist, is a defect of the template itself, not of any call site that renders it. `TemplateSignatureMergeRule` therefore reports it once, on line 1 of the template. `ViewCallSiteRule` uses the same memoized merge but does not repeat its errors.

### Backed components

A backed component's template body is typed from both sources, with the blade signature taking precedence:

```php
class UserProfile extends Component
{
    public function __construct(
        public User $user,
        public ?string $title = null,
    ) {}
}
```

```blade
@php
/**
 * @bladestan-signature
 * @var string $extraCssClass
 */
@endphp

<div class="{{ $extraCssClass }}">{{ $user->name }}</div>
```

The compiled body declares `User $user` and `?string $title` (from the class, via reflection over public properties and zero-argument methods) plus `string $extraCssClass` (from the signature). This is scope layering in the compiler, where the signature wins on a name collision, not the covariance merge used for `@extends`.

Usage sites of a backed component are covered from the class side: the compiled output of a template using `<x-user-profile :user="$u">` constructs the backing class (`$component = new UserProfile(user: $u)`), so PHPStan checks the attribute values against the constructor's parameter types directly.

### `@props` and anonymous components

For anonymous components, Blade's `@props([...])` directive declares which attributes become PHP variables and their defaults:

```blade
@props(['name' => '', 'active' => false])

<div class="{{ $active ? 'active' : '' }}">{{ $name }}</div>
```

When `@bladestan-signature` is present, it takes precedence for types and `@props` is used only for its runtime behavior (setting defaults, populating `$attributes`). Bladestan does not infer types from `@props` when a signature is available.

When `@bladestan-signature` is absent, `@props` types the component *body*:
- Variables with defaults → type inferred from default value (`string`, `bool`, etc.)
- Variables listed without defaults → `mixed`

`bladestan:generate-signatures` scaffolds a `@bladestan-signature` from the `@props` declaration, so the author only has to replace the inferred `mixed` types with real ones instead of writing the block from scratch.

**Component tags.** `<x-alert type="…">` compiles to `new AnonymousComponent(view: …, data: […])`, which `AnonymousComponentMatcher` recognises as a render site, so `ViewCallSiteRule` validates it like any other. `AddSlotsToAnonymousComponentData` first adds the rest of what reaches the view to `data`: named slots and snake case attributes. `PropsResolver` supplies the optionality: a prop with a default may be missing or `null`, and an `@aware` variable may come from a surrounding component. `{{ $attributes }}` on the tag makes the data unresolved. `mail::` components are skipped because their namespace only exists while a mail renders. The generator ignores these sites (`isComponent`), since a prop that some tags leave out would become nullable. Backed components are covered by their constructor instead.

## Call-Site Validation

`ViewCallSiteRule` is a standard PHPStan rule. `RenderSiteMatcher` and the matchers behind it in `NodeAnalyzer/` recognise the render sites. For a call like:

```php
view('welcome', ['title' => $title, 'user' => $user])
```

the rule:

1. Resolves `'welcome'` to its template file.
2. Reads the signature, merged along the `@extends` chain.
3. Checks the type of each passed variable against the declared one.
4. Reports variables that are missing, only passed conditionally, or of the wrong type.
5. Declares what it read to the result cache (see Dependency tracking).

A variable that is passed but not declared is allowed.

### Includes

The `view()` calls that `@include` is rewritten to are validated the same way. A signature variable that is not passed explicitly may come from the including scope, whose types come from that template's own signature:

- Neither passed nor in scope: *"Template header requires parameter $title of type string, but it was not provided."*
- Wrong type: *"Template header expects parameter $title of type string, but int given."*, or *"… given by the surrounding scope."* for a forwarded variable.

### Unresolved call sites

A site the resolvers cannot see through is reported rather than silently skipped. `ResolvedParameters` separates three states per variable: always passed, conditional (some shape, key or branch omits it), and unknown because `resolved` is false. A `RenderTemplateWithParameters` with a null `templateName` is a render site whose view is unknown.

| Option | Default | Identifier | Why that default |
|---|---|---|---|
| `reportUnresolvedData` | on | `bladestan.unresolvedData` | Only fires against a signature, which is opt-in, and always has a fix at the call site |
| `reportUnresolvedViewNames` | off | `bladestan.unresolvedViewName` | Dynamic names are common in legitimate wrappers, and no signature is known to be violated |
| `reportUnresolvedRouteParameters` | off | `bladestan.unresolvedRouteParameter` | A route group may supply the variable, so it can be a false positive |

**What reaches a view without being passed.** Shared data (`$app`, `$errors`, `View::share()`) and view composers satisfy a signature variable at any call site, with the type checked, and the site declares a dependency on them. Composers are matched by view name, and Blade passes data from child to layout only, so `MergedSignature::$declarations` keeps what each template in the `@extends` chain declares: a composer has to belong to the first template that declares the variable, or one below it. A composer that throws makes the data unresolved. `$loop` and the component variables (`$slot`, `$attributes`, `$componentName`, `$this`) are only satisfied by a surrounding scope that has them, or by the component class rendering the view. The generator still leaves all of these out of signatures (`BladeScopeVariables::isInternal()`).

**Component properties.** `ViewFunctionArgumentsNodeVisitor` records whether a view is returned by its method or rendered on the spot. A view returned from `render()`, `resolveView()` or `placeholder()` gets the class's public properties; one rendered on the spot does not; anything else, such as a helper method's, may or may not, so it is unresolved.

**`->with()` on a variable** is evaluated once per `return` of the view, using the calls that precede it, and only what every return has is certain. A call inside a closure makes the data unresolved.

**`first()` / `@includeFirst`** checks the first candidate that exists, which is the one rendered, and the last, which is the fallback. The files of missing candidates are declared as dependencies.

## Template Discovery

`TemplateDiscovery` finds templates through Laravel's view finder, covering the registered view paths and namespace hints. One file can be reachable under several view names (Livewire makes `views/layouts/app.blade.php` both `layouts.app` and `layouts::app`), and view composers are matched by name, so all of a template's names are kept. A template no view path leads to is reported as `bladestan.unreachableTemplate`.

## Dumping Types

Because templates are analysed as ordinary PHP, PHPStan's own debug helper works inside a `@php` block:

```blade
@php \PHPStan\dumpType($user); @endphp   {{-- Reports: App\Models\User --}}
```

## Signature Generation

An unsigned template's call sites go unchecked, so signatures are the cost of adopting Bladestan. The `bladestan:generate-signatures` artisan command removes most of it by harvesting the types PHPStan already infers at each render site and writing them into the templates.

How it works:

1. The command writes a throwaway PHPStan config that includes the project's own config plus `config/generate-signatures.neon`, which registers a collector (`ViewDataCollector`) and a reporting rule (`ViewSignatureCollectedDataRule`). A dedicated `tmpDir` keeps this run's result cache separate from the project's normal one.
2. One PHPStan run per pass harvests every render site the validator understands (`view()`, `View::make()`, Blade view methods, Mailable content, compiled `@include`). PHPStan has no first-class channel for returning structured data to a command, so each view's merged signature travels as a sentinel-prefixed JSON payload on a rule "error", read back from `--error-format=json` output.
3. A view rendered from several sites takes the union of the types each site passes; a variable some site omits becomes nullable. `mixed` never widens a concrete type from another site.
4. Partials reached only through bare `@include` have no explicit data; their inputs are the variables they read but never define (`TemplateFreeVariableCollector`), typed from what their includers forward. Since that requires the includers to be signed first, the command runs in passes until a pass writes nothing.
5. Anonymous components are reached through `<x-…>` tags rather than render calls, so they are scaffolded from their `@props` declaration instead (defaults infer types, the rest is `mixed` for the author to fill in).

`--dry-run` reports without writing, `--force` regenerates existing signatures, and signatures whose every type came out `mixed` are counted separately so the author knows which templates still need real types.

## Comparison With TwigStan

[TwigStan](https://github.com/twigstan/twigstan) is the Twig equivalent of Bladestan, and solves the same problem from the outside.

It is a wrapper CLI tool, not a PHPStan extension, and runs PHPStan several times as a subprocess: once to collect what is passed to each template, once on compiled and flattened templates to collect the types at each block boundary, and once more to analyse the result.

| Aspect | TwigStan (wrapper) | Bladestan (extension) |
|--------|--------------------|-----------------------|
| Editor integration, PHPStan Pro | Needs its own command | Works through PHPStan |
| Result caching | Templates rebuilt each run | PHPStan's incremental cache covers templates |
| Type source | Collected from render calls, or `{% types %}` | The template's signature |
| Inheritance | Parent flattened into each child | Signatures merged, each template analysed once |
| Passes | Several, in sequence | One, parallel |
| PHPStan API | Public API only | Replaces an internal parser service |

Its `{% types %}` tag plays the part of `@bladestan-signature`. A signature uses `@var` instead of a new directive because editors already understand it. Like TwigStan, Bladestan ignores errors that are only an artifact of generated code; each entry in `config/extension.neon` matches one exact message, and only in templates.

## File Structure

The main files:

```
src/
├── Blade/
│   └── PhpLineToTemplateLineResolver.php   # Maps compiled PHP lines back to template lines
├── Bootstrap/
│   ├── ForkedWorkerDetector.php            # Recognises a forked worker, which inherits the main process's argv
│   └── UnanalysedTemplateDetector.php      # Warns when a view directory is missing from PHPStan's paths
├── Compiler/
│   ├── BladeToPHPCompiler.php              # Template → standalone PHP (compileStandalone)
│   ├── ComponentScopeResolver.php          # Types a component body: class members, Livewire state, @props
│   ├── FileNameAndLineNumberAddingPreCompiler.php  # Injects file/line comments for remapping
│   ├── LivewireTagCompiler.php             # Livewire component tag handling
│   ├── PropsResolver.php                   # Reads @props and @aware: types, defaults, names
│   ├── SignatureExtractor.php              # Reads @bladestan-signature / implicit docblocks / @extends
│   ├── SignatureMerger.php                 # Merges @extends chains (covariance rules)
│   └── TypeStringValidator.php             # Guards type strings before TypeStringResolver sees them
├── Console/
│   ├── GenerateBladeSignaturesCommand.php  # artisan bladestan:generate-signatures
│   └── Extraction/                         # The collectors + data rule the generator runs under the hood
├── Discovery/
│   ├── TemplateDiscovery.php               # Finds all templates, with every view name each is reachable under
│   └── VendorDirectory.php                 # Tells Composer-installed templates from the project's own
├── Laravel/
│   ├── ApplicationBooter.php               # Boots the project's Laravel app on demand, once per process
│   ├── BladestanServiceProvider.php        # Registers the artisan command in a Laravel app
│   └── View/BladeCompilerFactory.php       # Builds a Blade compiler outside a running app
├── NodeAnalyzer/                           # Matchers that recognise view()/Mailable/View::make call sites
├── PhpParser/
│   ├── ArrayStringToArrayConverter.php
│   ├── SimplePhpParser.php
│   ├── BladeTemplateParser.php             # Registered as PHPStan's pathRoutingParser; compiles a template on parse
│   └── NodeVisitor/                        # AST visitors used during compilation
│       ├── AddSlotsToAnonymousComponentData.php # Adds slots to what an anonymous component tag passes
│       ├── TemplateLineNumberNodeVisitor.php # Rewrites node lines from compiled PHP to template lines
│       └── TransformIncludesToViewCalls.php  # Rewrites compiled @include into view() call sites
├── PHPStan/
│   ├── BladeEnvironmentValueExtension.php    # Result-cache value: Blade config, shared/composer data, view finder
│   └── TemplateSignatureValueExtension.php   # Result-cache value: one template's signature slices
├── Rules/
│   ├── TemplateCompilationDependencyRule.php # Declares a template's compile-time inputs to the result cache
│   ├── TemplateCompilationErrorRule.php    # Reports templates that fail to compile
│   ├── TemplateSignatureMergeRule.php      # Reports signature conflicts along an @extends chain
│   └── ViewCallSiteRule.php                # The single call-site rule: validates call sites against signatures
└── ValueObject/
    ├── TemplateSignature.php               # A template's declared variable contract
    └── ...                                 # Merged signatures, render sites, compiled output, $loop

tests/
├── Compiler/                               # Compiler unit tests + fixtures (input blade → expected PHP)
├── Rules/                                  # Rule tests with call-site fixtures and a shared neon config
├── skeleton/                               # A minimal Laravel view layout used as analysis input
│   ├── app/                                # Models and view classes the fixtures reference
│   └── resources/views/                    # Template fixtures (signed, implicit, extends, includes)
├── TestServiceProvider.php                 # Registers the skeleton view paths
└── laravel-test.sh                         # End-to-end run against a real project (Mailbook)

config/
├── extension.neon                                  # Extension wiring, scoped ignoreErrors
└── generate-signatures.neon                        # Collector wiring for the generator
```
