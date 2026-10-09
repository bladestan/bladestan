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
 * Determines the extra variables in scope inside a component template's body,
 * so a standalone-compiled component is analyzed with the same scope Blade
 * gives it at runtime.
 *
 * A template signature declares what a caller must pass; it says nothing about
 * the variables Blade injects into a component body. Those are `$attributes`,
 * `$slot`, `$componentName`, every `@props` variable, and (for a class
 * component) the class's public properties and zero-argument public methods,
 * which Blade merges into the view. Without them, a component body that reads
 * `{{ $slot }}`, `{{ $attributes->merge(...) }}`, or `{{ $order->total }}`
 * reports undefined variables that no signature could fix.
 *
 * A template is treated as a component when it declares `@props` or its view
 * name is a component view (the `components.` convention or a registered
 * component namespace). When the view resolves to a component class, its public
 * members are added too. Types returned here are parser-safe PHPDoc strings.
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

    public function __construct(
        private readonly BladeCompiler $bladeCompiler,
        private readonly PropsResolver $propsResolver,
        private readonly ReflectionProvider $reflectionProvider,
        private readonly TypeStringValidator $typeStringValidator,
    ) {
        $this->livewireComponentClassResolver = new LivewireComponentClassResolver();
    }

    /**
     * The variables Blade adds to a component body as PHPDoc type strings, or an
     * empty array when the template is not a component.
     *
     * @return array<string, string>
     */
    public function resolve(string $viewName, string $bladeContent): array
    {
        $this->consultedClasses = [];

        // Livewire component views get $this, $_instance, and $__livewire (all
        // the component instance) plus the component's public properties, which
        // Livewire exposes to the view as plain variables.
        $livewireClass = $this->resolveLivewireClass($viewName);
        if ($livewireClass !== null) {
            return $this->livewireScope($livewireClass);
        }

        $props = $this->propsResolver->types($bladeContent);
        if ($props === null && ! $this->isComponentView($viewName)) {
            return [];
        }

        // Lowest priority: an explicit @props entry or the template's signature wins.
        $scope = [];
        $backingClass = $this->resolveBackingClass($viewName);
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

    private function isComponentView(string $viewName): bool
    {
        if (str_starts_with($viewName, 'components.')) {
            return true;
        }

        foreach ($this->componentDirectoriesByPrefix() as $prefix => $directory) {
            if ($this->componentNamesUnderNamespace($viewName, $prefix, $directory) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every registered component prefix, mapped to the anonymous-component
     * directory rooted under it (an empty string when the prefix registers only
     * a class namespace).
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
        // A directory registered as `webshop::components` is rooted at the view
        // namespace, so match it against the remainder, which is already bare.
        $directoryPrefix = str_replace('/', '.', trim(Str::afterLast($directory, '::'), '/'));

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
