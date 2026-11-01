<?php

declare(strict_types=1);

namespace Bladestan\PhpParser;

use Bladestan\Blade\TemplateLineMap;
use Bladestan\Compiler\BladeToPHPCompiler;
use Bladestan\Discovery\TemplateDiscovery;
use Bladestan\Discovery\VendorDirectory;
use Bladestan\Laravel\ApplicationBooter;
use Bladestan\PhpParser\NodeVisitor\TemplateLineNumberNodeVisitor;
use Bladestan\PHPStan\BladeEnvironmentValueExtension;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Nop;
use PhpParser\NodeTraverser;
use PHPStan\DependencyInjection\Container;
use PHPStan\Parser\Parser;
use Throwable;

/**
 * Gives PHPStan the compiled form of a `.blade.php` file, with template line
 * numbers, so that it can treat templates like any other PHP file.
 *
 * Replaces PHPStan's `pathRoutingParser` and forwards everything else to it.
 *
 * @see \Bladestan\Tests\PhpParser\BladeTemplateParserTest
 */
final class BladeTemplateParser implements Parser
{
    /**
     * Compilation failures, reported by TemplateCompilationErrorRule. Kept on
     * the AST so that they survive PHPStan's parser cache.
     */
    public const COMPILATION_ERRORS_ATTRIBUTE = 'bladestanCompilationErrors';

    /**
     * The `classes` and `environment` keys the compiled form depends on.
     * TemplateCompilationDependencyRule declares them to the result cache,
     * since a parser has no scope to do it with.
     */
    public const DEPENDENCIES_ATTRIBUTE = 'bladestanCompilationDependencies';

    private const TEMPLATE_SUFFIX = '.blade.php';

    private ?BladeToPHPCompiler $bladeToPHPCompiler = null;

    /**
     * Absolute template path => the Laravel view names it can be rendered under.
     *
     * @var array<string, non-empty-list<string>>|null
     */
    private ?array $viewNames = null;

    public function __construct(
        private readonly Parser $wrappedParser,
        private readonly Parser $compiledTemplateParser,
        private readonly Container $container,
    ) {
    }

    /**
     * PHPStan calls this on its `pathRoutingParser` without an interface
     * declaring it.
     *
     * @param list<string> $files
     */
    public function setAnalysedFiles(array $files): void
    {
        if (! method_exists($this->wrappedParser, 'setAnalysedFiles')) {
            return;
        }

        $this->wrappedParser->setAnalysedFiles($files);
    }

    /**
     * @return list<Stmt>
     */
    public function parseFile(string $file): array
    {
        if (! str_ends_with($file, self::TEMPLATE_SUFFIX)) {
            return array_values($this->wrappedParser->parseFile($file));
        }

        return $this->parseTemplate($file);
    }

    /**
     * @return list<Stmt>
     */
    public function parseString(string $sourceCode): array
    {
        return array_values($this->wrappedParser->parseString($sourceCode));
    }

    /**
     * @return list<Stmt>
     */
    private function parseTemplate(string $file): array
    {
        // Errors in installed templates are not actionable. Skipping them also
        // avoids compiling every package view when `vendor` is scanned.
        if (VendorDirectory::contains($file)) {
            return [];
        }

        try {
            return $this->compileAndParse($file);
        } catch (Throwable $throwable) {
            // Nothing says which input the failure came from, so any of the
            // application-wide ones may be what fixes it.
            return $this->diagnosticOnly(sprintf(
                'View [%s] could not be compiled: %s',
                basename($file),
                $throwable->getMessage(),
            ), 'bladestan.compilation', [
                BladeEnvironmentValueExtension::FINDER,
                BladeEnvironmentValueExtension::COMPILER,
                BladeEnvironmentValueExtension::SHARED,
            ]);
        }
    }

    /**
     * @return list<Stmt>
     * @throws Throwable
     */
    private function compileAndParse(string $file): array
    {
        $viewNames = $this->viewNames($file);
        if ($viewNames === []) {
            return $this->diagnosticOnly(
                sprintf(
                    "Template %s is not reachable through any of Laravel's registered view paths, so it cannot be "
                    . 'compiled. Move it under a registered view directory, or register its directory with the view '
                    . 'finder.',
                    basename($file),
                ),
                'bladestan.unreachableTemplate',
                [BladeEnvironmentValueExtension::FINDER],
            );
        }

        $phpFileContentsWithLineMap = $this->compiler()
            ->compileStandalone($file, $viewNames[0], array_slice($viewNames, 1));

        $statements = array_values($this->compiledTemplateParser->parseString($phpFileContentsWithLineMap->phpFileContents));

        $templateLineMap = TemplateLineMap::fromResolvedLines($phpFileContentsWithLineMap->phpToTemplateLines);
        $this->rewriteLineNumbers($statements, $templateLineMap);

        $errors = [];
        foreach ($phpFileContentsWithLineMap->errors as [$message, $identifier]) {
            $errors[] = [
                'message' => $message,
                'identifier' => $identifier,
            ];
        }

        if ($statements === []) {
            $statements = [new Nop()];
        }

        $statements[0]->setAttribute(self::COMPILATION_ERRORS_ATTRIBUTE, $errors);

        // The view names the template compiled under came from the view finder.
        $statements[0]->setAttribute(self::DEPENDENCIES_ATTRIBUTE, [
            'classes' => $phpFileContentsWithLineMap->classDependencies,
            'environment' => [
                BladeEnvironmentValueExtension::FINDER,
                ...$phpFileContentsWithLineMap->environmentDependencies,
            ],
        ]);

        return $statements;
    }

    /**
     * @param list<Stmt> $statements
     */
    private function rewriteLineNumbers(array $statements, TemplateLineMap $templateLineMap): void
    {
        $nodeTraverser = new NodeTraverser();
        $nodeTraverser->addVisitor(new TemplateLineNumberNodeVisitor($templateLineMap));
        $nodeTraverser->traverse($statements);

        if ($statements === []) {
            return;
        }

        // Drop PHPStan's inline ignores. They are recorded by compiled line,
        // without saying whether each was for the same or the next line, so
        // they cannot be mapped to a template line reliably.
        $statements[0]->setAttribute('linesToIgnore', []);
        $statements[0]->setAttribute('linesToIgnoreParseErrors', []);
    }

    /**
     * @param list<string> $environmentDependencies the configuration whose change may resolve the failure
     * @return list<Stmt>
     */
    private function diagnosticOnly(string $message, string $identifier, array $environmentDependencies): array
    {
        $nop = new Nop();
        $nop->setAttribute(self::COMPILATION_ERRORS_ATTRIBUTE, [[
            'message' => $message,
            'identifier' => $identifier,
        ]]);
        $nop->setAttribute(self::DEPENDENCIES_ATTRIBUTE, [
            'classes' => [],
            'environment' => $environmentDependencies,
        ]);

        return [$nop];
    }

    /**
     * @return list<string>
     * @throws Throwable
     */
    private function viewNames(string $file): array
    {
        if ($this->viewNames === null) {
            ApplicationBooter::boot();
            $this->viewNames = $this->container->getByType(TemplateDiscovery::class)
                ->discoverViewNames();
        }

        return $this->viewNames[$file] ?? $this->viewNames[realpath($file) ?: $file] ?? [];
    }

    /**
     * Fetched lazily, because PHPStan constructs this parser before the
     * application can be booted.
     *
     * @throws Throwable
     */
    private function compiler(): BladeToPHPCompiler
    {
        if (! $this->bladeToPHPCompiler instanceof BladeToPHPCompiler) {
            ApplicationBooter::boot();
            $this->bladeToPHPCompiler = $this->container->getByType(BladeToPHPCompiler::class);
        }

        return $this->bladeToPHPCompiler;
    }
}
