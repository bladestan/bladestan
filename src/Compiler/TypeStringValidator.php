<?php

declare(strict_types=1);

namespace Bladestan\Compiler;

use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ParserException;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\Type\ErrorType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;
use function array_key_exists;
use function in_array;

/**
 * Resolves the PHPDoc type strings of a signature without throwing.
 *
 * Types pasted from `dumpType` are often invalid, and an exception from
 * TypeStringResolver inside a rule would abort the whole run.
 */
final class TypeStringValidator
{
    /**
     * Null records a rejected type.
     *
     * @var array<string, Type|null>
     */
    private array $resolvedTypeCache = [];

    public function __construct(
        private readonly Lexer $lexer,
        private readonly TypeParser $typeParser,
        private readonly TypeStringResolver $typeStringResolver,
    ) {
    }

    public function isValid(string $typeString): bool
    {
        try {
            $tokens = new TokenIterator($this->lexer->tokenize($typeString));
            $this->typeParser->parse($tokens);
            $tokens->consumeTokenType(Lexer::TOKEN_END);
        } catch (ParserException) {
            return false;
        }

        return true;
    }

    /**
     * Null when it is not valid PHPDoc.
     */
    public function resolve(string $typeString): ?Type
    {
        if (array_key_exists($typeString, $this->resolvedTypeCache)) {
            return $this->resolvedTypeCache[$typeString];
        }

        if (! $this->isValid($typeString)) {
            return $this->resolvedTypeCache[$typeString] = null;
        }

        return $this->resolvedTypeCache[$typeString] = $this->typeStringResolver->resolve($typeString);
    }

    /**
     * Whether part of the type means nothing, such as `int<10, 5>`. PHPStan
     * accepts anything for such a type.
     */
    public function isUnresolvable(Type $type): bool
    {
        $isUnresolvable = false;
        TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$isUnresolvable): Type {
            $isUnresolvable = $isUnresolvable
                || $type instanceof ErrorType
                || ($type instanceof NeverType && ! $type->isExplicit());

            return $isUnresolvable ? $type : $traverse($type);
        });

        return $isUnresolvable;
    }

    /**
     * Describe a type as PHPDoc that can be parsed back. `describe()` output is
     * not always valid (`hasOffsetValue(...)`), so fall back to a coarser form.
     */
    public function describe(Type $type): string
    {
        foreach ([VerbosityLevel::precise(), VerbosityLevel::typeOnly()] as $verbosityLevel) {
            $described = $type->describe($verbosityLevel);
            if ($this->isValid($described)) {
                return $described;
            }
        }

        return 'mixed';
    }

    /**
     * Adds the leading backslash that PHPStan leaves out when it describes $type.
     */
    public function qualifyClassNames(string $typeString, Type $type): string
    {
        $classNames = $type->getReferencedClasses();
        $tokens = $this->lexer->tokenize($typeString);

        $qualified = '';
        foreach ($tokens as $index => $token) {
            $value = $token[Lexer::VALUE_OFFSET];
            if ($token[Lexer::TYPE_OFFSET] === Lexer::TOKEN_IDENTIFIER
                && in_array($value, $classNames, true)
                && ! $this->isShapeKey($tokens, $index)
            ) {
                $value = '\\' . $value;
            }

            $qualified .= $value;
        }

        return $qualified;
    }

    /**
     * A key can be spelled like a class: `array{Closure: Closure}`.
     *
     * @param list<array{string, int, int}> $tokens
     */
    private function isShapeKey(array $tokens, int $index): bool
    {
        $next = $tokens[$index + 1][Lexer::TYPE_OFFSET] ?? null;
        if ($next === Lexer::TOKEN_NULLABLE) {
            $next = $tokens[$index + 2][Lexer::TYPE_OFFSET] ?? null;
        }

        return $next === Lexer::TOKEN_COLON;
    }
}
