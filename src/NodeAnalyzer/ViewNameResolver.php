<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\PHPStan\BladeEnvironmentValueExtension;
use InvalidArgumentException;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

final class ViewNameResolver
{
    public function __construct(
        private readonly TemplateFilePathResolver $templateFilePathResolver,
    ) {
    }

    /**
     * Every view an argument the call requires can name.
     *
     * @return list<string|null> Null stands for a view that is not known
     */
    public function resolveArgument(CallLike $callLike, int $position, string $name, Scope $scope): array
    {
        $arg = CallArguments::find($callLike, $position, $name);
        if (! $arg instanceof Arg && CallArguments::hasSpread($callLike)) {
            return [null];
        }

        return $this->resolve($arg, $scope);
    }

    /**
     * Every view the argument can name.
     *
     * @return list<string|null> Null stands for a view that is not known
     */
    public function resolve(?Arg $arg, Scope $scope): array
    {
        return $arg instanceof Arg ? $this->namesIn($scope->getType($arg->value)) : [];
    }

    /**
     * Of a list of candidates, the first that exists, which is the one
     * rendered, and the last, which is the fallback.
     *
     * @return list<string|null> Null stands for a view that is not known
     */
    public function resolveFirst(CallLike $callLike, int $position, string $name, Scope $scope): array
    {
        $arg = CallArguments::find($callLike, $position, $name);
        if (! $arg instanceof Arg) {
            return CallArguments::hasSpread($callLike) ? [null] : [];
        }

        $constantArrays = $scope->getType($arg->value)
            ->getConstantArrays();
        if ($constantArrays === []) {
            return [null];
        }

        $names = [];
        foreach ($constantArrays as $constantArray) {
            if ($constantArray->getOptionalKeys() !== []) {
                return [null];
            }

            $names = [...$names, ...$this->renderedOf($constantArray->getValueTypes(), $scope)];
        }

        return array_values(array_unique($names, SORT_REGULAR));
    }

    /**
     * @param array<Type> $candidates
     * @return list<string|null>
     */
    private function renderedOf(array $candidates, Scope $scope): array
    {
        $fallback = array_pop($candidates);
        if (! $fallback instanceof Type) {
            return [];
        }

        $names = [];
        foreach ($candidates as $candidate) {
            $isRendered = true;
            foreach ($this->namesIn($candidate) as $name) {
                if ($name === null || $this->exists($name, $scope)) {
                    $names[] = $name;
                }

                $isRendered = $isRendered && $name !== null && in_array($name, $names, true);
            }

            if ($isRendered) {
                break;
            }
        }

        return [...$names, ...$this->namesIn($fallback)];
    }

    private function exists(string $viewName, Scope $scope): bool
    {
        // Creating or removing the view changes which candidate is rendered.
        if ($scope instanceof DependencyTracker) {
            $scope->trackValueDependency(BladeEnvironmentValueExtension::class, BladeEnvironmentValueExtension::FINDER);
        }

        try {
            $this->templateFilePathResolver->resolveExistingFilePath($viewName);

            return true;
        } catch (InvalidArgumentException) {
            if ($scope instanceof DependencyTracker) {
                foreach ($this->templateFilePathResolver->candidateFilePathsBefore($viewName, null) as $candidate) {
                    $scope->trackFileDependency($candidate);
                }
            }

            return false;
        }
    }

    /**
     * @return list<string|null> Null stands for a view that is not known
     */
    public function namesIn(Type $type): array
    {
        $names = [];
        foreach (TypeCombinator::removeNull($type)->getConstantStrings() as $constantStringType) {
            $names[] = $constantStringType->getValue();
        }

        if ($names !== []) {
            return $names;
        }

        // Such as a mailable, or null for a view that is not used.
        return $type->isString()
            ->no() ? [] : [null];
    }
}
