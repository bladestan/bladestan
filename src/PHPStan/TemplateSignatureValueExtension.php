<?php

declare(strict_types=1);

namespace Bladestan\PHPStan;

use Bladestan\Compiler\SignatureExtractor;
use Bladestan\ValueObject\MergedSignature;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\ResultCache\ResultCacheValueExtension;

/**
 * Lets PHPStan's result cache notice changes to a template's contract, keyed by
 * its path. Editing only the body leaves the value, and so the callers'
 * results, alone.
 *
 * Templates are hashed one by one, not as a merged chain, so that no view name
 * has to be resolved and no application booted.
 *
 * @see \Bladestan\Tests\PHPStan\TemplateSignatureValueExtensionTest
 */
final class TemplateSignatureValueExtension implements ResultCacheValueExtension
{
    private const MISSING = 'missing';

    /**
     * Templates do not change during a run.
     *
     * @var array<string, string>
     */
    private array $values = [];

    public function __construct(
        private readonly SignatureExtractor $signatureExtractor,
        private readonly string $currentWorkingDirectory,
    ) {
    }

    public static function track(DependencyTracker $dependencyTracker, MergedSignature $mergedSignature): void
    {
        foreach ($mergedSignature->templateFiles as $templateFile) {
            $dependencyTracker->trackValueDependency(self::class, $templateFile);
        }

        foreach ($mergedSignature->candidateFiles as $candidateFile) {
            $dependencyTracker->trackFileDependency($candidateFile);
        }
    }

    public function getValue(string $key): string
    {
        return $this->values[$key] ??= $this->computeValue($key);
    }

    public function keyToResultCache(string $key): string
    {
        $prefix = rtrim($this->currentWorkingDirectory, '/\\') . DIRECTORY_SEPARATOR;
        if (str_starts_with($key, $prefix)) {
            return substr($key, strlen($prefix));
        }

        return $key;
    }

    public function keyFromResultCache(string $storedKey): string
    {
        if ($this->isAbsolute($storedKey)) {
            return $storedKey;
        }

        return rtrim($this->currentWorkingDirectory, '/\\') . DIRECTORY_SEPARATOR . $storedKey;
    }

    private function computeValue(string $templateFile): string
    {
        $contents = @file_get_contents($templateFile);
        if ($contents === false) {
            return self::MISSING;
        }

        return hash('xxh128', $this->signatureExtractor->extractSignatureRelevantContent($contents));
    }

    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('#^[a-zA-Z]:[/\\\\]#', $path) === 1
            || str_contains($path, '://');
    }
}
