<?php

declare(strict_types=1);

namespace Bladestan\ValueObject;

use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

/**
 * The variables a render site passes. `$resolved` is false when there may be
 * more than could be determined, in which case none can be called missing.
 */
final class ResolvedParameters
{
    /**
     * @param array<string, Type> $parameters
     * @param list<string> $conditional Names in `$parameters` that are only passed on some code paths
     */
    public function __construct(
        public readonly array $parameters,
        public readonly bool $resolved = true,
        public readonly array $conditional = [],
    ) {
    }

    /**
     * One variable whose name is one of several.
     *
     * @param list<string> $names
     */
    public static function oneOf(array $names, Type $type): self
    {
        return new self(array_fill_keys($names, $type), $names !== [], count($names) > 1 ? $names : []);
    }

    /**
     * Data that is one of several sets. Only what all of them pass is certain.
     *
     * @param list<self> $alternatives
     */
    public static function fromAlternatives(array $alternatives): self
    {
        if ($alternatives === []) {
            return new self([], false);
        }

        $typesByName = [];
        $conditional = [];
        $resolved = true;
        foreach ($alternatives as $alternative) {
            $resolved = $resolved && $alternative->resolved;
            $conditional = [...$conditional, ...$alternative->conditional];
            foreach ($alternative->parameters as $name => $type) {
                $typesByName[$name][] = $type;
            }
        }

        $parameters = [];
        foreach ($typesByName as $name => $types) {
            $parameters[$name] = TypeCombinator::union(...$types);
            if (count($types) < count($alternatives)) {
                $conditional[] = $name;
            }
        }

        return new self($parameters, $resolved, array_values(array_unique($conditional)));
    }

    public function asConditional(): self
    {
        return new self($this->parameters, $this->resolved, array_keys($this->parameters));
    }

    /**
     * Add variables that win over the ones already here.
     */
    public function withOverrides(self $other): self
    {
        $resolvedParameters = $other->withFallback($this);

        // Keeps the order they were passed in, which a generated signature follows.
        return new self(
            array_replace($this->parameters, $resolvedParameters->parameters),
            $resolvedParameters->resolved,
            $resolvedParameters->conditional,
        );
    }

    /**
     * Add variables that lose to the ones already here.
     */
    public function withFallback(self $other): self
    {
        $always = array_diff_key($other->parameters, array_flip($other->conditional));

        $parameters = $this->parameters + $other->parameters;
        $conditional = [];
        foreach ($this->conditional as $name) {
            if (isset($other->parameters[$name])) {
                $parameters[$name] = TypeCombinator::union($this->parameters[$name], $other->parameters[$name]);
            }

            if (! isset($always[$name])) {
                $conditional[] = $name;
            }
        }

        foreach ($other->conditional as $name) {
            if (! isset($this->parameters[$name])) {
                $conditional[] = $name;
            }
        }

        return new self($parameters, $this->resolved && $other->resolved, $conditional);
    }
}
