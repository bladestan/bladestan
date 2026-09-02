<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use function in_array;
use function str_starts_with;

/**
 * Recognises variables Blade supplies itself, which are never missing at a call
 * site and never belong in a generated signature.
 *
 * `$message` is not one of them: only mail views get it, so the mail render
 * sites record it instead.
 */
final class BladeScopeVariables
{
    /**
     * @var list<string>
     */
    private const INTERNAL_NAMES = [
        'loop',
        'errors',
        'componentName',
        'attributes',
        'slot',
        'app',
        'this',
        '_instance',
    ];

    /**
     * Blade prefixes the rest with `__` (`$__env`, `$__data`, `$__currentLoopData`, ...).
     */
    public static function isInternal(string $name): bool
    {
        return str_starts_with($name, '__') || in_array($name, self::INTERNAL_NAMES, true);
    }
}
