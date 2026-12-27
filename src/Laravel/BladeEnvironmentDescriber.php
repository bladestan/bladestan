<?php

declare(strict_types=1);

namespace Bladestan\Laravel;

use Closure;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\FileViewFinder;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;

/**
 * Describes the application's view configuration as text, for telling whether
 * it changed between runs. Requires a booted application.
 *
 * A callable is described by its source, so a change inside a method it calls
 * goes unnoticed.
 *
 * @see \Bladestan\Tests\Laravel\BladeEnvironmentDescriberTest
 */
final class BladeEnvironmentDescriber
{
    /**
     * Blade compiler properties that hold configuration. Most are protected,
     * and some only exist in certain Laravel versions.
     *
     * @var list<string>
     */
    private const COMPILER_PROPERTIES = [
        'extensions',
        'customDirectives',
        'conditions',
        'prepareStringsForCompilationUsing',
        'precompilers',
        'echoHandlers',
        'rawTags',
        'contentTags',
        'escapedTags',
        'echoFormat',
        'anonymousComponentPaths',
        'anonymousComponentNamespaces',
        'classComponentAliases',
        'classComponentNamespaces',
        'compilesComponentTags',
    ];

    public function describeCompiler(BladeCompiler $bladeCompiler): string
    {
        $configuration = [];
        foreach (self::COMPILER_PROPERTIES as $propertyName) {
            if (! property_exists($bladeCompiler, $propertyName)) {
                continue;
            }

            $configuration[$propertyName] = $this->describeValue(
                (new ReflectionProperty($bladeCompiler, $propertyName))->getValue($bladeCompiler)
            );
        }

        return serialize($configuration);
    }

    public function describeFinder(): string
    {
        $finder = resolve(ViewFactory::class)->getFinder();
        if (! $finder instanceof FileViewFinder) {
            return $finder::class;
        }

        return serialize([$finder->getPaths(), $finder->getHints(), $finder->getExtensions()]);
    }

    private function describeValue(mixed $value): string
    {
        $reflection = is_callable($value) ? $this->reflectCallable($value) : null;
        if ($reflection instanceof ReflectionFunctionAbstract) {
            return $this->describeFunction($reflection);
        }

        if (is_array($value)) {
            $described = [];
            foreach ($value as $key => $item) {
                $described[$key] = $this->describeValue($item);
            }

            return serialize($described);
        }

        if (is_object($value)) {
            return $value::class;
        }

        return serialize($value);
    }

    private function reflectCallable(callable $callable): ?ReflectionFunctionAbstract
    {
        try {
            if ($callable instanceof Closure) {
                return new ReflectionFunction($callable);
            }

            if (is_string($callable)) {
                return str_contains($callable, '::')
                    ? new ReflectionMethod($callable)
                    : new ReflectionFunction($callable);
            }

            if (is_array($callable)) {
                return new ReflectionMethod($callable[0], $callable[1]);
            }

            if (is_object($callable)) {
                return new ReflectionMethod($callable, '__invoke');
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function describeFunction(ReflectionFunctionAbstract $reflectionFunctionAbstract): string
    {
        $fileName = $reflectionFunctionAbstract->getFileName();
        $startLine = $reflectionFunctionAbstract->getStartLine();
        $endLine = $reflectionFunctionAbstract->getEndLine();
        if ($fileName === false || $startLine === false || $endLine === false) {
            return 'internal ' . $reflectionFunctionAbstract->getName();
        }

        $lines = @file($fileName);
        if ($lines === false) {
            return $fileName . ':' . $startLine;
        }

        return implode('', array_slice($lines, $startLine - 1, $endLine - $startLine + 1));
    }
}
