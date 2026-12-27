<?php

declare(strict_types=1);

namespace Bladestan\Compiler;

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Str;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Component;
use Illuminate\View\ComponentAttributeBag;
use Illuminate\View\ComponentSlot;
use Livewire\Component as LivewireComponent;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;

/**
 * The variables Blade or Livewire injects into a component's body, which no signature declares.
 *
 * @see \Bladestan\Tests\Compiler\ComponentScopeResolverTest
 */
final class ComponentScopeResolver
{
    /**
     * Commonly overridden, so their declaring class does not give them away as framework methods.
     *
     * @var list<string>
     */
    private const IGNORED_METHODS = ['render', 'resolveView', 'shouldRender', 'view', 'data', 'withName', 'withAttributes'];

    private readonly LivewireComponentClassResolver $livewireComponentClassResolver;

    /**
     * Includes missing classes, because creating one changes the scope.
     *
     * @var array<string, true>
     */
    private array $consultedClasses = [];

    /**
     * @var list<array{string, string}>
     */
    private array $errors = [];

    public function __construct(
        private readonly BladeCompiler $bladeCompiler,
        private readonly PropsResolver $propsResolver,
        private readonly ReflectionProvider $reflectionProvider,
        private readonly TypeStringValidator $typeStringValidator,
    ) {
        $this->livewireComponentClassResolver = new LivewireComponentClassResolver();
    }

    /**
     * Variable name => PHPDoc type, empty when the template is not a component. A class named by the signature wins
     * over the one the view name leads to.
     *
     * @param string|null $declaredClass The class the signature names with `@bladestan-component`
     * @param string|null $thisType The type the signature declares for `$this`, which names a Livewire component's view
     * @param list<string> $otherViewNames Further names the same template can be rendered under
     * @return array<string, string>
     */
    public function resolve(
        string $viewName,
        string $bladeContent,
        ?string $declaredClass = null,
        ?string $thisType = null,
        array $otherViewNames = [],
    ): array {
        $viewNames = [$viewName, ...$otherViewNames];
        $this->consultedClasses = [];
        $this->errors = [];

        $props = $this->propsResolver->types($bladeContent);

        if ($declaredClass !== null) {
            $this->consultedClasses[$declaredClass] = true;

            if ($this->isLivewireComponent($declaredClass)) {
                return $this->livewireScope($declaredClass);
            }

            if (class_exists($declaredClass) && is_subclass_of($declaredClass, Component::class)) {
                return $this->componentScope($props, $declaredClass);
            }

            $this->errors[] = [
                "@bladestan-component names {$declaredClass}, which is not a Blade or Livewire component class.",
                'bladestan.signature',
            ];
        }

        $livewireClass = $this->livewireClassFromThisType($thisType)
            ?? $this->firstResolved($viewNames, $this->resolveLivewireClass(...));
        if ($livewireClass !== null) {
            return $this->livewireScope($livewireClass);
        }

        $backingClass = $this->firstResolved($viewNames, $this->resolveBackingClass(...));
        $isUnderComponentDirectory = array_filter($viewNames, $this->isUnderComponentDirectory(...)) !== [];
        if ($props === null && $backingClass === null && ! $isUnderComponentDirectory) {
            return [];
        }

        return $this->componentScope($props, $backingClass);
    }

    /**
     * @template T of object
     * @param list<string> $viewNames
     * @param callable(string): (class-string<T>|null) $resolveClass
     * @return class-string<T>|null
     */
    private function firstResolved(array $viewNames, callable $resolveClass): ?string
    {
        foreach ($viewNames as $viewName) {
            $class = $resolveClass($viewName);
            if ($class !== null) {
                return $class;
            }
        }

        return null;
    }

    /**
     * Problems from the last resolve() call, as message and identifier pairs.
     *
     * @return list<array{string, string}>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * @param array<string, string>|null $props
     * @param class-string<Component>|null $backingClass
     * @return array<string, string>
     */
    private function componentScope(?array $props, ?string $backingClass): array
    {
        // Lowest priority: an explicit @props entry or the template's signature wins.
        $scope = [];
        if ($backingClass !== null) {
            $scope = $this->reflectMembers($backingClass);
        }

        $scope['slot'] = '\\' . ComponentSlot::class;
        $scope['componentName'] = 'string';

        // Declared here because the compiled `@props` output only types it in
        // some Laravel versions.
        $scope['attributes'] = '\\' . ComponentAttributeBag::class;

        return [...$scope, ...($props ?? [])];
    }

    /**
     * @return list<string>
     */
    public function getConsultedClasses(): array
    {
        return array_keys($this->consultedClasses);
    }

    /**
     * A class namespace does not count, because it says nothing about views that share its prefix.
     */
    private function isUnderComponentDirectory(string $viewName): bool
    {
        if (str_starts_with($viewName, 'components.')) {
            return true;
        }

        // A directory registered with `Blade::anonymousComponentPath()` becomes a
        // view namespace of its own, named by a hash.
        foreach ($this->bladeCompiler->getAnonymousComponentPaths() as $anonymousComponentPath) {
            if (is_array($anonymousComponentPath)
                && is_string($anonymousComponentPath['prefixHash'] ?? null)
                && str_starts_with($viewName, $anonymousComponentPath['prefixHash'] . '::')
            ) {
                return true;
            }
        }

        foreach ($this->bladeCompiler->getAnonymousComponentNamespaces() as $prefix => $directory) {
            if (! is_string($prefix) || ! is_string($directory)) {
                continue;
            }

            $directoryPrefix = $this->directoryViewPrefix($directory);
            if ($directoryPrefix === '') {
                continue;
            }

            $rest = str_starts_with($viewName, $prefix . '::')
                ? substr($viewName, strlen($prefix) + 2)
                : $viewName;
            if (str_starts_with($rest, $directoryPrefix . '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * `webshop::components` becomes `components`, the prefix component names
     * get within the namespace.
     */
    private function directoryViewPrefix(string $directory): string
    {
        return str_replace('/', '.', trim(Str::afterLast($directory, '::'), '/'));
    }

    /**
     * An empty string marks a prefix that only has a class namespace.
     *
     * @return array<string, string>
     */
    private function componentDirectoriesByPrefix(): array
    {
        $directories = [];

        foreach (array_keys($this->bladeCompiler->getClassComponentNamespaces()) as $prefix) {
            if (is_string($prefix)) {
                $directories[$prefix] = '';
            }
        }

        foreach ($this->bladeCompiler->getAnonymousComponentNamespaces() as $prefix => $directory) {
            if (is_string($prefix) && is_string($directory)) {
                $directories[$prefix] = $directory;
            }
        }

        return $directories;
    }

    /**
     * @return class-string<Component>|null
     */
    private function resolveBackingClass(string $viewName): ?string
    {
        $directories = $this->componentDirectoriesByPrefix();

        foreach ($this->bladeCompiler->getClassComponentNamespaces() as $prefix => $namespace) {
            if (! is_string($prefix) || ! is_string($namespace)) {
                continue;
            }

            foreach ($this->componentNamesUnderNamespace($viewName, $prefix, $directories[$prefix] ?? '') as $componentName) {
                $class = $this->buildComponentClass($namespace, $componentName);
                if ($class !== null) {
                    return $class;
                }
            }
        }

        if (str_starts_with($viewName, 'components.')) {
            return $this->buildComponentClass(
                $this->applicationNamespace() . 'View\\Components',
                substr($viewName, strlen('components.')),
            );
        }

        return null;
    }

    /**
     * The component names a view name can stand for under one registered
     * prefix, most specific first. With prefix `shop` and directory
     * `components`, all of `shop::components.card`, `shop::card` and
     * `components.card` mean `card`.
     *
     * @return list<string>
     */
    private function componentNamesUnderNamespace(string $viewName, string $prefix, string $directory): array
    {
        $directoryPrefix = $this->directoryViewPrefix($directory);

        if (! str_starts_with($viewName, $prefix . '::')) {
            return $directoryPrefix !== '' && str_starts_with($viewName, $directoryPrefix . '.')
                ? [substr($viewName, strlen($directoryPrefix) + 1)]
                : [];
        }

        $rest = substr($viewName, strlen($prefix) + 2);
        if ($directoryPrefix !== '' && str_starts_with($rest, $directoryPrefix . '.')) {
            return [substr($rest, strlen($directoryPrefix) + 1), $rest];
        }

        return [$rest];
    }

    /**
     * @template T of object
     * @param class-string<T> $baseClass
     * @return class-string<T>|null
     */
    private function buildComponentClass(string $namespace, string $componentName, string $baseClass = Component::class): ?string
    {
        $pieces = array_map(
            static fn (string $piece): string => ucfirst(Str::camel($piece)),
            explode('.', $componentName),
        );
        $class = trim($namespace, '\\') . '\\' . implode('\\', $pieces);
        $this->consultedClasses[$class] = true;

        if (class_exists($class) && is_subclass_of($class, $baseClass)) {
            /** @var class-string<T> $class */
            return $class;
        }

        return null;
    }

    /**
     * @return class-string<LivewireComponent>|null
     */
    private function resolveLivewireClass(string $viewName): ?string
    {
        if (! class_exists(LivewireComponent::class) || ! str_starts_with($viewName, 'livewire.')) {
            return null;
        }

        $componentName = substr($viewName, strlen('livewire.'));

        $registeredClass = $this->livewireComponentClassResolver->resolve($componentName);
        if ($registeredClass !== null) {
            $this->consultedClasses[$registeredClass] = true;

            return $registeredClass;
        }

        return $this->buildComponentClass(
            $this->livewireClassNamespace(),
            $componentName,
            LivewireComponent::class,
        );
    }

    /**
     * The Livewire component named by the signature's `$this` type, for a view
     * that does not follow the `livewire.*` convention.
     *
     * @return class-string<LivewireComponent>|null
     */
    private function livewireClassFromThisType(?string $thisType): ?string
    {
        if ($thisType === null || preg_match('/^\\\\?([A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*)$/', $thisType, $matches) !== 1) {
            return null;
        }

        $this->consultedClasses[$matches[1]] = true;

        return $this->isLivewireComponent($matches[1]) ? $matches[1] : null;
    }

    /**
     * @phpstan-assert-if-true class-string<LivewireComponent> $class
     */
    private function isLivewireComponent(string $class): bool
    {
        return class_exists(LivewireComponent::class)
            && class_exists($class)
            && is_subclass_of($class, LivewireComponent::class);
    }

    /**
     * @param class-string<LivewireComponent> $class
     * @return array<string, string>
     */
    private function livewireScope(string $class): array
    {
        // Public methods are Livewire actions (wire:click), not view variables;
        // $this->method() resolves through the typed $this instead.
        $scope = $this->reflectMembers($class, LivewireComponent::class, includeMethods: false);

        $scope['this'] = '\\' . $class;
        $scope['_instance'] = '\\' . $class;
        $scope['__livewire'] = '\\' . $class;

        return $scope;
    }

    private function livewireClassNamespace(): string
    {
        try {
            $namespace = Container::getInstance()
                ->make('config')
                ->get('livewire.class_namespace');

            return is_string($namespace) ? $namespace : 'App\\Livewire';
        } catch (Throwable) {
            return 'App\\Livewire';
        }
    }

    private function applicationNamespace(): string
    {
        try {
            return Container::getInstance()
                ->make(Application::class)
                ->getNamespace();
        } catch (Throwable) {
            return 'App\\';
        }
    }

    /**
     * @param class-string $class
     * @param class-string $frameworkBase
     * @return array<string, string>
     */
    private function reflectMembers(string $class, string $frameworkBase = Component::class, bool $includeMethods = true): array
    {
        $reflectionClass = new ReflectionClass($class);
        $classReflection = $this->reflectionProvider->getClass($class);

        $members = [];

        foreach ($reflectionClass->getProperties(ReflectionProperty::IS_PUBLIC) as $reflectionProperty) {
            if ($reflectionProperty->isStatic()) {
                continue;
            }

            if ($this->isFrameworkMember($reflectionProperty->getDeclaringClass()->getName(), $frameworkBase)) {
                continue;
            }

            $members[$reflectionProperty->getName()] = $this->describeMember(
                $classReflection->getNativeProperty($reflectionProperty->getName())
                    ->getReadableType(),
            );
        }

        if (! $includeMethods) {
            return $members;
        }

        foreach ($reflectionClass->getMethods(ReflectionMethod::IS_PUBLIC) as $reflectionMethod) {
            if ($reflectionMethod->isStatic()) {
                continue;
            }

            if ($reflectionMethod->isAbstract()) {
                continue;
            }

            if ($reflectionMethod->getNumberOfRequiredParameters() > 0) {
                continue;
            }

            $name = $reflectionMethod->getName();
            if (str_starts_with($name, '__')) {
                continue;
            }

            if (in_array($name, self::IGNORED_METHODS, true)) {
                continue;
            }

            if ($this->isFrameworkMember($reflectionMethod->getDeclaringClass()->getName(), $frameworkBase)) {
                continue;
            }

            $returnType = $this->describeMember(
                $classReflection->getNativeMethod($name)
                    ->getOnlyVariant()
                    ->getReturnType(),
            );
            // Otherwise only the first part of a union would belong to the closure.
            $members[$name] = '\Closure(): ' . (strpbrk($returnType, '|&') === false ? $returnType : "({$returnType})");
        }

        return $members;
    }

    /**
     * @param class-string $frameworkBase
     */
    private function isFrameworkMember(string $declaringClass, string $frameworkBase): bool
    {
        return $declaringClass === $frameworkBase || is_subclass_of($frameworkBase, $declaringClass);
    }

    /**
     * `static` and template types mean nothing outside the class.
     */
    private function describeMember(Type $type): string
    {
        $type = TypeTraverser::map(
            $type,
            static fn (Type $type, callable $traverse): Type => match (true) {
                $type instanceof StaticType => $type->getStaticObjectType(),
                $type instanceof TemplateType => $traverse($type->getBound()),
                default => $traverse($type),
            },
        );

        return $this->typeStringValidator->qualifyClassNames($this->typeStringValidator->describe($type), $type);
    }
}
