<?php

declare(strict_types=1);

namespace Bladestan\Console;

use Bladestan\Compiler\PropsResolver;
use Bladestan\Compiler\SignatureExtractor;
use Bladestan\Console\Extraction\ViewSignatureCollectedDataRule;
use Bladestan\Discovery\TemplateDiscovery;
use Bladestan\Discovery\VendorDirectory;
use Bladestan\PhpParser\ArrayStringToArrayConverter;
use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use JsonException;
use PhpParser\ConstExprEvaluator;
use PhpParser\PrettyPrinter\Standard;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Writes `@bladestan-signature` docblocks from the types PHPStan infers at each
 * render site. Runs PHPStan with an extra collector and reads the signatures
 * back from its JSON output.
 *
 * Anonymous components are never passed to a render call, so theirs come from
 * `@props`.
 */
final class GenerateBladeSignaturesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'bladestan:generate-signatures
        {--path=* : Directories or files to scan for render calls (default: the paths already configured in the PHPStan config)}
        {--phpstan= : Path to the PHPStan binary (default: the one installed by Composer)}
        {--config= : PHPStan config file (auto-detected when omitted)}
        {--force : Refresh templates that already have a signature}
        {--dry-run : Report what would change without writing templates}';

    /**
     * @var string
     */
    protected $description = 'Generate @bladestan-signature docblocks from types inferred at view() call sites';

    public function __construct(
        private readonly SignatureExtractor $signatureExtractor,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $configFile = $this->resolveConfigFile();
        if ($configFile === null) {
            $this->error(
                'No PHPStan config found. Pass --config, or create a phpstan.neon that includes Bladestan.',
            );

            return self::FAILURE;
        }

        $scanPaths = $this->explicitScanPaths();
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        // A partial can only be typed once its includers are signed, so repeat
        // until a pass changes nothing. A dry run writes nothing to build on.
        $maxPasses = $dryRun ? 1 : 10;

        $signed = 0;
        $skipped = 0;
        $empty = 0;
        $passes = 0;

        $lowConfidence = 0;

        // Write each template at most once, or `--force` would never settle.
        $writtenThisRun = [];

        for ($pass = 1; $pass <= $maxPasses; $pass++) {
            $this->info(sprintf(
                'Harvesting view() and @include types with PHPStan (pass %d, scanning %s)...',
                $pass,
                $scanPaths !== null ? implode(', ', $scanPaths) : "the PHPStan config's own paths",
            ));

            $payloads = $this->harvest($configFile, $scanPaths);
            if ($payloads === null) {
                return self::FAILURE;
            }

            $passes = $pass;
            $wrote = 0;
            $skipped = 0;
            $empty = 0;

            foreach ($payloads as $payload) {
                if (isset($writtenThisRun[$payload['template']])) {
                    continue;
                }

                if ($payload['variables'] === []) {
                    $empty++;
                    continue;
                }

                $payload['variables'] = $this->keepDeclaredTypes($payload['template'], $payload['variables']);
                if (! $this->applySignature($payload, $force, $dryRun)) {
                    $skipped++;
                    continue;
                }

                $writtenThisRun[$payload['template']] = true;
                $wrote++;

                $low = $this->carriesOnlyMixedTypes($payload['variables']);
                if ($low) {
                    $lowConfidence++;
                }

                $this->line(
                    '  ' . ($dryRun ? 'would sign' : 'signed') . ": {$payload['view']}"
                    . ($low ? ' (only mixed types, needs real types)' : ''),
                );
            }

            $signed += $wrote;
            if ($wrote === 0) {
                break;
            }
        }

        $this->newLine();
        $this->info('Scaffolding anonymous component signatures from @props...');
        $components = $this->scaffoldComponentSignatures($dryRun);

        $this->newLine();
        $this->info(sprintf(
            'Done in %d pass(es). %d signed (%d carry only mixed types), %d component(s) scaffolded from @props, %d already-signed skipped, %d rendered with no data.',
            $passes,
            $signed,
            $lowConfidence,
            $components,
            $skipped,
            $empty,
        ));

        if ($lowConfidence > 0) {
            $this->comment(sprintf(
                'The %d signature(s) typed only as mixed declare their inputs but check no types; replace the mixed types with real ones to get them analysed.',
                $lowConfidence,
            ));
        }

        return self::SUCCESS;
    }

    /**
     * @param array<string, string> $variables
     */
    private function carriesOnlyMixedTypes(array $variables): bool
    {
        foreach ($variables as $variable) {
            foreach (explode('|', ltrim($variable, '?')) as $part) {
                if ($part !== 'mixed' && $part !== 'null') {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Existing signatures are kept even with `--force`, since `@props` can never say more than they do.
     */
    private function scaffoldComponentSignatures(bool $dryRun): int
    {
        try {
            $templates = (new TemplateDiscovery())->discoverTemplates();
        } catch (Throwable) {
            // The templates could not be discovered.
            return 0;
        }

        $propsResolver = new PropsResolver(
            new ArrayStringToArrayConverter(new Standard(), new ConstExprEvaluator()),
        );

        $scaffolded = 0;
        foreach ($templates as $file => $view) {
            // Third-party components cannot be annotated in place.
            if (VendorDirectory::contains($file)) {
                continue;
            }

            $source = @file_get_contents($file);
            if ($source === false) {
                continue;
            }

            $props = $propsResolver->types($source);
            if ($props === null) {
                continue;
            }

            if ($props === []) {
                continue;
            }

            $payload = [
                'template' => $file,
                'view' => $view,
                'variables' => $this->keepDeclaredTypes($file, $props),
            ];

            if ($this->applySignature($payload, false, $dryRun)) {
                $scaffolded++;
                $this->line('  ' . ($dryRun ? 'would scaffold' : 'scaffolded') . ": {$view}");
            }
        }

        return $scaffolded;
    }

    private function resolveConfigFile(): ?string
    {
        $configured = $this->stringOption('config');
        if ($configured !== '') {
            $absolute = $this->absolute($configured);

            return is_file($absolute) ? $absolute : null;
        }

        foreach (['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'] as $candidate) {
            $absolute = $this->absolute($candidate);
            if (is_file($absolute)) {
                return $absolute;
            }
        }

        return null;
    }

    /**
     * @return list<string>|null Absolute scan paths, or null when `--path`
     *         was not given and the config's own paths should be used.
     */
    private function explicitScanPaths(): ?array
    {
        /** @var list<string> $paths */
        $paths = (array) $this->option('path');
        if ($paths === []) {
            return null;
        }

        return array_values(array_filter(
            array_map(fn (string $path): string => $this->absolute($path), $paths),
            fn (string $path): bool => file_exists($path),
        ));
    }

    /**
     * @param list<string>|null $scanPaths Explicit `--path` override, or null
     *        to reuse the PHPStan config's own paths.
     * @return list<array{template: string, view: string, variables: array<string, string>}>|null
     *         Null when the analysis could not be run or its output could not be
     *         understood (already reported to the user).
     */
    private function harvest(string $configFile, ?array $scanPaths): ?array
    {
        if ($scanPaths === []) {
            $this->warn('  no scan path exists; nothing to analyse.');

            return [];
        }

        $tmpDir = sys_get_temp_dir() . '/bladestan-signatures-' . md5($this->basePath());
        if (! is_dir($tmpDir) && ! mkdir($tmpDir, 0o777, true) && ! is_dir($tmpDir)) {
            $this->error("  could not create a temporary directory at {$tmpDir}");

            return null;
        }

        $neonFile = $tmpDir . '/config.neon';
        file_put_contents($neonFile, $this->buildAnalysisConfig($configFile, $scanPaths, $tmpDir . '/cache'));

        try {
            $process = new Process(
                [
                    ...$this->phpstanCommand(),
                    'analyse',
                    '--error-format=json',
                    '--no-progress',
                    '--no-interaction',
                    '-c',
                    $neonFile,
                ],
                $this->basePath(),
                // laravel/pao replaces the JSON report with its own when an AI agent runs the command.
                [
                    'PAO_DISABLE' => '1',
                ],
            );
            $process->setTimeout(null);
            $process->run();
            $output = $process->getOutput();
            $errorOutput = $process->getErrorOutput();
        } catch (ProcessException $processException) {
            $this->error('  PHPStan could not be run: ' . $processException->getMessage());

            return null;
        } finally {
            @unlink($neonFile);
        }

        return $this->parsePayloads($output, $errorOutput);
    }

    /**
     * View directories are always included, since that is where `@include` calls are. A plain `paths:` key is appended
     * to the project's paths, while `paths!:` replaces them. The separate `tmpDir` leaves the project's result cache
     * alone.
     *
     * @param list<string>|null $scanPaths
     */
    private function buildAnalysisConfig(string $configFile, ?array $scanPaths, string $cacheDir): string
    {
        $viewRoots = (new TemplateDiscovery())->getViewRoots();
        $fragment = dirname(__DIR__, 2) . '/config/generate-signatures.neon';

        $lines = [
            'includes:',
            '    - ' . $configFile,
            '    - ' . $fragment,
            'parameters:',
            '    tmpDir: ' . $cacheDir,
        ];

        if ($scanPaths === null) {
            $lines[] = '    paths:';
            foreach ($viewRoots as $viewRoot) {
                $lines[] = '        - ' . $viewRoot;
            }

            return implode("\n", $lines) . "\n";
        }

        $paths = [...$scanPaths, ...$viewRoots];

        $lines[] = '    paths!:';
        foreach ($paths as $path) {
            $lines[] = '        - ' . $path;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return list<array{template: string, view: string, variables: array<string, string>}>|null
     */
    private function parsePayloads(string $output, string $errorOutput): ?array
    {
        try {
            $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->error('  PHPStan did not return analysable output. Its output was:');
            $this->line(trim($output . "\n" . $errorOutput));

            return null;
        }

        if (! is_array($decoded) || ! is_array($decoded['files'] ?? null)) {
            $this->error('  PHPStan did not return its usual JSON report. Something may be replacing it. It returned:');
            $this->line(Str::limit(trim($output . "\n" . $errorOutput), 1000));

            return null;
        }

        /** @var array<string, array{messages?: list<array{message?: string, identifier?: string}>}> $files */
        $files = $decoded['files'];

        $prefix = ViewSignatureCollectedDataRule::SENTINEL . ' ';
        $payloads = [];
        foreach ($files as $file) {
            foreach ($file['messages'] ?? [] as $message) {
                $text = $message['message'] ?? '';
                if (! str_starts_with($text, $prefix)) {
                    continue;
                }

                try {
                    /** @var array{template: string, view: string, variables: array<string, string>} $payload */
                    $payload = json_decode(substr($text, strlen($prefix)), true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    continue;
                }

                $payloads[] = $payload;
            }
        }

        return $payloads;
    }

    /**
     * Keep what the author declared where the harvest has nothing better: a
     * type it only sees as `mixed`, or a variable no call site passes. If the
     * latter is really gone, the missing-parameter check will say so.
     *
     * @param array<string, string> $harvested
     * @return array<string, string>
     */
    private function keepDeclaredTypes(string $template, array $harvested): array
    {
        $contents = @file_get_contents($template);
        if ($contents === false) {
            return $harvested;
        }

        $declared = $this->signatureExtractor->extract($contents)
            ->variables;
        foreach ($harvested as $name => $type) {
            if (isset($declared[$name]) && $this->carriesOnlyMixedTypes([
                $name => $type,
            ])) {
                $harvested[$name] = $declared[$name];
            }
        }

        return $harvested + $declared;
    }

    /**
     * @param array{template: string, view: string, variables: array<string, string>} $payload
     */
    private function applySignature(array $payload, bool $force, bool $dryRun): bool
    {
        $contents = @file_get_contents($payload['template']);
        if ($contents === false) {
            $this->warn("  could not read template for view [{$payload['view']}]");

            return false;
        }

        $hasSignature = $this->signatureExtractor->hasExplicitSignature($contents);
        if ($hasSignature && ! $force) {
            return false;
        }

        // Call sites cannot tell which component a view belongs to, so carry
        // the declared class over.
        $componentClass = $this->signatureExtractor->extractComponentClass($contents);
        $body = $hasSignature ? $this->signatureExtractor->stripSignatureBlock($contents) : $contents;
        $newContents = $this->buildSignature($payload['variables'], $componentClass) . $body;
        if ($newContents === $contents) {
            return false;
        }

        if (! $dryRun) {
            file_put_contents($payload['template'], $newContents);
        }

        return true;
    }

    /**
     * @param array<string, string> $variables
     */
    private function buildSignature(array $variables, ?string $componentClass = null): string
    {
        // Indented the way blade-formatter does it, so that running it leaves no diff.
        $lines = ['@php', '    /**', '     * @bladestan-signature'];
        if ($componentClass !== null) {
            $lines[] = '     * @bladestan-component \\' . $componentClass;
        }

        foreach ($variables as $name => $type) {
            $lines[] = '     * @var ' . $type . ' $' . $name;
        }

        $lines[] = '     */';
        $lines[] = '@endphp';

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return list<string>
     */
    private function phpstanCommand(): array
    {
        $binary = $this->stringOption('phpstan');
        if ($binary !== '') {
            return [$this->absolute($binary)];
        }

        // Run through PHP because Composer's Windows wrapper only exists in its
        // bin directory, whose location is not known at runtime.
        return [
            (new PhpExecutableFinder())->find() ?: 'php',
            InstalledVersions::getInstallPath('phpstan/phpstan') . '/phpstan',
        ];
    }

    private function absolute(string $path): string
    {
        return str_starts_with($path, '/') ? $path : $this->basePath() . '/' . $path;
    }

    /**
     * The project root. Not Laravel's base path, which under Testbench is a
     * skeleton application rather than the package.
     */
    private function basePath(): string
    {
        return getcwd() ?: $this->laravel->basePath();
    }

    private function stringOption(string $name): string
    {
        $value = $this->option($name);

        return is_string($value) ? $value : '';
    }
}
