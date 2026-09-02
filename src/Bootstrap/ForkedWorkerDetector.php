<?php

declare(strict_types=1);

namespace Bladestan\Bootstrap;

use function debug_backtrace;
use function in_array;
use const DEBUG_BACKTRACE_IGNORE_ARGS;

/**
 * Recognises a forked parallel worker, which inherits the main process's argv
 * and so looks like the `analyse` run itself. Only the call stack tells:
 * PHPStan runs a worker's bootstrap files from inside its worker runner.
 *
 * @see \Bladestan\Tests\Bootstrap\ForkedWorkerDetectorTest
 */
final class ForkedWorkerDetector
{
    /**
     * @var list<string>
     */
    private const WORKER_RUNNERS = ['PHPStan\Parallel\WorkerRunner', 'PHPStan\Command\FixerWorkerRunner'];

    public function isWorker(): bool
    {
        return $this->hasWorkerFrame(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
    }

    /**
     * @param list<array{class?: string}> $frames
     */
    public function hasWorkerFrame(array $frames): bool
    {
        foreach ($frames as $frame) {
            if (in_array($frame['class'] ?? '', self::WORKER_RUNNERS, true)) {
                return true;
            }
        }

        return false;
    }
}
