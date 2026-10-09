<?php

declare(strict_types=1);

namespace Bladestan\ValueObject;

/**
 * A template's signature merged with its `@extends` chain, along with what was
 * read to produce it, for the result cache to depend on.
 */
final class MergedSignature
{
    /**
     * @param list<string> $errors
     * @param list<string> $templateFiles every template in the chain, the starting one first
     * @param list<string> $candidateFiles absent files whose creation would change the chain
     * @param list<array{viewName: string|null, variables: list<string>}> $declarations what each template in the
     *     chain declares by itself. The starting one has no name here, because callers can use different ones.
     */
    public function __construct(
        public readonly TemplateSignature $signature,
        public readonly array $errors = [],
        public readonly array $templateFiles = [],
        public readonly array $candidateFiles = [],
        public readonly array $declarations = [],
    ) {
    }
}
