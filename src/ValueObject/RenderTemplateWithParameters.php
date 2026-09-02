<?php

declare(strict_types=1);

namespace Bladestan\ValueObject;

use PHPStan\Type\Type;

final class RenderTemplateWithParameters
{
    public function __construct(
        /**
         * Null when it is not known which view is rendered.
         */
        public readonly ?string $templateName,
        /**
         * @var array<string, Type>
         */
        public readonly array $parametersArray,
        /**
         * True when variables in the surrounding scope also reach the template,
         * as with `@include`.
         */
        public readonly bool $forwardsScope = false,
        /**
         * True when the data could not be fully resolved, so a variable that
         * looks missing may still be passed.
         */
        public readonly bool $hasUnresolvedData = false,
        /**
         * Names in `$parametersArray` supplied by Laravel instead of the
         * caller, such as `$message` in a mail view.
         *
         * @var list<string>
         */
        public readonly array $suppliedVariables = [],
        /**
         * Names in `$parametersArray` that are only passed on some code paths,
         * which does not satisfy a required variable.
         *
         * @var list<string>
         */
        public readonly array $conditionalVariables = [],
        /**
         * The parameters in the URI of a route that renders the template, or
         * null when no route does. A route group can add more.
         *
         * @var list<string>|null
         */
        public readonly ?array $routeParameters = null,
        /**
         * True for an anonymous component, whose `@props` can have defaults.
         */
        public readonly bool $isComponent = false,
    ) {
    }

    /**
     * @param list<string> $suppliedVariables
     * @param list<string>|null $routeParameters
     */
    public static function fromResolved(
        ?string $templateName,
        ResolvedParameters $resolvedParameters,
        array $suppliedVariables = [],
        bool $forwardsScope = false,
        ?array $routeParameters = null,
        bool $isComponent = false,
    ): self {
        return new self(
            $templateName,
            $resolvedParameters->parameters,
            $forwardsScope,
            ! $resolvedParameters->resolved,
            $suppliedVariables,
            $resolvedParameters->conditional,
            $routeParameters,
            $isComponent,
        );
    }
}
