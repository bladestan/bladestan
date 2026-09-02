<?php

declare(strict_types=1);

namespace Bladestan\ValueObject;

final class TemplateSignature
{
    /**
     * @param array<string, string> $variables Variable name => PHPDoc type string (e.g. ['name' => 'string', 'user' => '\App\Models\User'])
     * @param bool $isExplicit Whether the signature came from an explicit `@bladestan-signature` marker
     */
    public function __construct(
        public readonly array $variables,
        public readonly bool $isExplicit = false,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->variables === [];
    }

    public function hasVariable(string $name): bool
    {
        return isset($this->variables[$name]);
    }

    public function getVariableType(string $name): ?string
    {
        return $this->variables[$name] ?? null;
    }

    /**
     * @return list<string>
     */
    public function getVariableNames(): array
    {
        return array_keys($this->variables);
    }

    /**
     * Existing variables are not overwritten.
     *
     * @param array<string, string> $additionalVariables
     */
    public function withAdditionalVariables(array $additionalVariables): self
    {
        return new self($this->variables + $additionalVariables, $this->isExplicit);
    }

    /**
     * Variables from $other win on conflict.
     */
    public function mergedWith(self $other): self
    {
        return new self([...$this->variables, ...$other->variables], $this->isExplicit || $other->isExplicit);
    }
}
