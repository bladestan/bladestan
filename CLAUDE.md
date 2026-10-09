# Agent Guidelines for Bladestan

Bladestan is a PHPStan extension that runs static analysis on Blade templates in Laravel projects. It compiles each `.blade.php` template to plain PHP once, lets PHPStan analyze the compiled output as an ordinary file, and reports errors back against the original template. It also validates that every `view()` call and `@include` satisfies the target template's declared signature.

## Before You Start

Read these first to orient yourself:

- `docs/ARCHITECTURE.md` for the template-centric design: how templates are compiled and analyzed, and how call sites are validated. This is the map for the whole extension, including the file structure and how result caching works. Read the sections relevant to your change before making it.
- `config/extension.neon` for the service wiring and PHPStan registration. Everything the extension exposes is registered here.
- `src/Rules/ViewCallSiteRule.php`, the single PHPStan rule that validates `view()` and `@include` call sites.
- `src/Compiler/BladeToPHPCompiler.php`, which turns a template into standalone PHP (`compileStandalone()`).
- `src/PhpParser/BladeTemplateParser.php`, the seam that hands PHPStan that compiled PHP when it asks for a template's statements.

## Reference: PHPStan's source

Bladestan lives inside PHPStan's analysis pipeline, so when you need to know how PHPStan actually behaves (how bootstrap files are executed, how the result cache decides staleness, how `paths` and `ignoreErrors` are resolved, how parallel workers are spawned), read the real code in [phpstan/phpstan-src](https://github.com/phpstan/phpstan-src) rather than guessing. Use a local checkout if there is one. Several design decisions in this extension come directly from tracing that source (for example, bootstrap files run in every worker process, and extension-provided `paths` are ignored by file discovery). When a change depends on PHPStan internals, confirm the behaviour against that source before relying on it.

## Completing a Feature

### 1. Write the code

- New template-contract logic goes in `Compiler/` (`SignatureExtractor`, `SignatureMerger`) and `ValueObject/TemplateSignature.php`.
- Compilation changes go in `Compiler/BladeToPHPCompiler.php` and the AST visitors in `PhpParser/NodeVisitor/`.
- Call-site recognition goes in `NodeAnalyzer/`; validation logic goes in `Rules/ViewCallSiteRule.php`.
- Template-to-PHPStan plumbing (what PHPStan is handed for a template, and in which coordinates) goes in `PhpParser/BladeTemplateParser.php`.
- Any new compile-time input must be added to the dependency relay (`BladeTemplateParser` to `TemplateCompilationDependencyRule`), or its changes will leave stale results. See "Dependency tracking" in `docs/ARCHITECTURE.md`.
- Register any new service in `config/extension.neon`. If a class is only referenced through the container (a rule, a formatter, a meta extension), add it to the `class-leak` skip list in `.github/workflows/code_analysis.yml`, since the leak checker cannot see container wiring.

### 2. Write tests

- Compiler tests live in `tests/Compiler/`. Input-to-output fixtures pair a Blade template with its expected compiled PHP.
- Rule tests live in `tests/Rules/` and extend PHPStan's `RuleTestCase`. Add a fixture `.php` file that makes the call, and assert the expected messages and lines.
- Template fixtures go in `tests/skeleton/resources/views/`. Models and view classes they reference go in `tests/skeleton/app/`.
- Test the contract from both ends: the compiled output of a template and the call-site validation against it. For `@extends`, cover the merge (a child that narrows a parent type, and a call site missing a parent-only variable).

### 3. Update user-facing docs

If the change affects how people install, configure, or annotate templates, update `README.md`. If it changes the design, update `docs/ARCHITECTURE.md`. Follow the writing style in Conventions below.

Keep `CHANGELOG.md` current: add a line under `[Unreleased]` for any change a user would notice (a new capability, a changed default, a removed option, a fix to already-released behaviour). Write it as a general claim, not a checklist of sub-features, in the same voice as the rest of the file. Two things do not belong there: fixes to code that has never been released (from a user's view the bug never existed, so it is just part of the unreleased feature), and internal-only work (tests, refactors, dead-code removal, changes to internal docs). When in doubt about whether something is user-facing, it probably belongs in `README.md` rather than the changelog.

### 4. Run the checks

```bash
composer test        # phpunit
composer phpstan     # analyzes Bladestan's own source
vendor/bin/ecs       # coding standard (composer fix-cs to apply)
vendor/bin/rector --dry-run   # run without --dry-run to apply
```

Everything must pass with zero failures before the task is done. ECS and Rector both rewrite code, so run the fixing form and re-check rather than hand-editing around them. When a change is nontrivial and touches the compilation or validation path, also run the end-to-end script (`tests/laravel-test.sh` clones Mailbook and analyzes it) or at least a manual `phpstan analyse` against a real Laravel project, since the unit tests do not exercise parallel workers or the bootstrap.

## Discovered Bugs

If you find a bug while working, whether or not it relates to your task, fix it properly or note it clearly for the user. Do not paper over it with a workaround (renaming a variable to dodge a collision, suppressing a diagnostic, catching and swallowing an exception) and move on. A workaround that hides a real problem is worse than the problem, because the next person has to rediscover it.

## Conventions

- **No suppression to lower the error count.** Every error Bladestan emits must come from correct signature resolution and type analysis. Hiding a false positive by adding a special case, widening a type to `mixed`, or scoping an `ignoreErrors` entry to make a symptom disappear is not a fix. A tool that reports nothing has no false positives either. If an error fires incorrectly, fix the resolution that feeds it; if that is too large for the current task, tell the user rather than masking it. The scoped `ignoreErrors` in `extension.neon` exist only for identifiers that are genuinely meaningless in generated template code, and new entries there need the same justification.
- **Reuse the one validation path.** There is a single call-site rule and a single signature pipeline. When you need to answer "what does this template expect?" or "does this call satisfy it?", use `SignatureMerger` and `ViewCallSiteRule`. Do not add a second, lighter resolver that handles only today's case; it will diverge and silently miss every future fix. If the shared path lacks a capability, add it there so all call-site kinds benefit.
- **Docblocks carry types, not descriptions.** Add PHPDoc where native types fall short (`array<string, string>`, `list<...>`, `class-string<T>`, value-object shapes, `@throws`). Obvious functions, public ones included, need no docblock, and one that needs the tags does not need a sentence as well. See Comments below for when prose is worth adding.
- **PHP resolution order.** When merging members or signatures, respect PHP's actual precedence: a class's own members over trait members over the parent chain over mixins; a child signature may narrow a parent's type but never widen it.

### User-facing writing style

These apply to `README.md`, `CHANGELOG.md`, `UPGRADE.md`, release notes, and any other documentation a user reads. Contributor documentation (`docs/ARCHITECTURE.md`, this file) is exempt.

- **Write for users, not for the code.** Describe what someone sees or does, not the internal class or method that makes it happen. Names like `SignatureMerger` belong in this file, not in the README.
- **Prefer general claims over checklists of sub-features.** Enumerating what works implies the unlisted parts do not. Write "`@include` is validated against the partial's signature" rather than listing every include variant. The reader should come away trusting the feature, not auditing it.
- **No em-dashes.** They read as machine-written. Use a period, a comma, parentheses, or start a new sentence. This is a hard rule for user-facing text.
- **Organize by impact.** Put what most users hit first (install, signatures, call-site errors) before edge cases (variance rules, third-party template overrides).

### Comments

Comments and docblock prose say why, never what. This applies to tests as well.

- **The delete test.** If the next reader would understand the code and not be surprised without the comment, do not write it. It has to carry something the code cannot: a hidden constraint, surprising Blade, Livewire or PHPStan behaviour, a deliberate choice that looks like an oversight, or why the obvious alternative fails.
- **The "because" test.** A why-comment can nearly always be phrased with _because_, _otherwise_, _so that_ or _deliberately_. If none fit, it describes mechanics.
- **Keep it short.** One line is normal, three is a lot. Wrap at 120 columns. Longer design rationale goes in `docs/ARCHITECTURE.md`.
- **Do not narrate tests.** The test name and assertions say what is checked. Comment only on why a setup or expectation is not what a reader would expect.
- **No history.** Do not describe earlier designs or fixed bugs ("the old pipeline", "previously reported"), and do not name tickets, versions or PRs. Git links a change to its reason.
- **Point at code with `@see`**, not with a file path in prose, so that tooling notices when the target moves.

### Terminal safety

Prefer the Write and Edit tools for creating or changing files rather than shell heredocs (`<< 'EOF'`) or long `echo`/`printf` pipelines. Heredocs can hang an interactive terminal, and the dedicated tools give the user a reviewable diff. Use the shell for running commands and for read-only inspection (`grep`, `sed`, `find`), not for authoring multi-line file content.
