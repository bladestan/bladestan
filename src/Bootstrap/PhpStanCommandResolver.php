<?php

declare(strict_types=1);

namespace Bladestan\Bootstrap;

use function array_map;
use function array_slice;
use function count;
use function explode;
use function implode;
use function in_array;
use function preg_match;
use function preg_quote;
use function str_starts_with;

/**
 * Works out from argv which PHPStan command a process is running, so the
 * bootstrap can limit its advisories to the main `analyse` process.
 *
 * Follows Symfony Console: the command is the first token not starting with
 * `-`, and `analyse` when there is none.
 *
 * @see \Bladestan\Tests\Bootstrap\PhpStanCommandResolverTest
 */
final class PhpStanCommandResolver
{
    public const ANALYSE = 'analyse';

    public const WORKER = 'worker';

    public const FIXER_WORKER = 'fixer:worker';

    /**
     * Every command name PHPStan's binary answers to. The full list is needed
     * because Symfony accepts any unambiguous abbreviation (`phpstan an`).
     *
     * @var list<string>
     */
    private const COMMANDS = [
        self::ANALYSE,
        'analyze',
        self::WORKER,
        self::FIXER_WORKER,
        'clear-result-cache',
        'dump-parameters',
        'diagnose',
        'help',
        'list',
        'completion',
    ];

    /**
     * @var array<string, string>
     */
    private const ALIASES = [
        'analyze' => self::ANALYSE,
    ];

    /**
     * A token that matches no command, or several, is returned unchanged, because PHPStan rejects it.
     *
     * @param list<string> $argv
     */
    public function resolve(array $argv): string
    {
        $name = $this->commandName($argv);

        // Symfony treats an empty token like an absent one.
        if ($name === '') {
            return self::ANALYSE;
        }

        return $this->canonicalName($name);
    }

    /**
     * @param list<string> $argv
     */
    public function isAnalyse(array $argv): bool
    {
        return $this->resolve($argv) === self::ANALYSE;
    }

    /**
     * @param list<string> $argv
     */
    public function isWorker(array $argv): bool
    {
        $command = $this->resolve($argv);

        return $command === self::WORKER || $command === self::FIXER_WORKER;
    }

    /**
     * Empty when no command is named.
     *
     * @param list<string> $argv
     */
    private function commandName(array $argv): string
    {
        foreach (array_slice($argv, 1) as $token) {
            if (str_starts_with($token, '-')) {
                continue;
            }

            return $token;
        }

        return '';
    }

    private function canonicalName(string $name): string
    {
        // Symfony matches abbreviations per segment: `f:w` finds
        // `fixer:worker`.
        $expression = '{^' . implode('[^:]*:', array_map(
            static fn (string $segment): string => preg_quote($segment, '{}'),
            explode(':', $name),
        )) . '[^:]*}';

        /** @var list<string> $matched */
        $matched = [];
        foreach (self::COMMANDS as $spelling) {
            if (preg_match($expression, $spelling) !== 1) {
                continue;
            }

            $canonical = self::ALIASES[$spelling] ?? $spelling;
            if (! in_array($canonical, $matched, true)) {
                $matched[] = $canonical;
            }
        }

        return count($matched) === 1 ? $matched[0] : $name;
    }
}
