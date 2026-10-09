<?php

namespace Bladestan\Compiler;

use Bladestan\Exception\ShouldNotHappenException;
use Bladestan\PhpParser\ArrayStringToArrayConverter;
use Bladestan\PhpParser\SimplePhpParser;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;
use ReflectionNamedType;

class LivewireTagCompiler
{
    /**
     * @see https://regex101.com/r/T2rrSI/1
     * @var string Regex to find each Livewire block
     */
    private const LIVEWIRE_REGEX = '/\s*\$__split = function \(\$name, \$params = \[\]\) {
\s*    return \[\$name, \$params\];
\s*};
(.+?)
\s*unset\(\$__split\);
(?:\s*if \(isset\(\$__slots\)\) {
\s*    unset\(\$__slots\);
\s*})?/s';

    /**
     * Includes missing classes, because creating one changes the output.
     *
     * @var array<string, true>
     */
    private array $referencedClasses = [];

    private readonly LivewireComponentClassResolver $livewireComponentClassResolver;

    /**
     * Create a new component tag compiler.
     */
    public function __construct(
        protected ArrayStringToArrayConverter $arrayStringToArrayConverter,
        private readonly SimplePhpParser $simplePhpParser,
        private readonly Standard $standard,
    ) {
        $this->livewireComponentClassResolver = new LivewireComponentClassResolver();
    }

    /**
     * @return list<string>
     */
    public function getReferencedClasses(): array
    {
        return array_keys($this->referencedClasses);
    }

    public function replace(string $rawPhpContent): string
    {
        $this->referencedClasses = [];

        return preg_replace_callback(self::LIVEWIRE_REGEX, function (array $match): string {
            [$name, $params] = $this->splitArguments($match[1]);
            if (! $name instanceof String_) {
                // Which component it is stays unknown, but what it is passed can still be analysed.
                return sprintf(
                    '[$__name, $__params] = [%s, %s];',
                    $this->standard->prettyPrintExpr($name),
                    $this->standard->prettyPrintExpr($params),
                );
            }

            $attributes = $this->arrayStringToArrayConverter->convert($this->standard->prettyPrintExpr($params));
            $attributes = collect($attributes)
                ->reject(fn (string $value, string $key): bool => self::isReservedParam($key))
                ->mapWithKeys(fn (string $value, string $key): array => [
                    Str::camel($key) => $value,
                ])
                ->all();

            return $this->componentString($name->value, $attributes);
        }, $rawPhpContent) ?? throw new ShouldNotHappenException('preg_replace_callback error');
    }

    /**
     * The component name and parameters, from the `$__split(...)` call Livewire generates.
     *
     * @return array{Expr, Expr}
     */
    private function splitArguments(string $block): array
    {
        $call = (new NodeFinder())->findFirst(
            $this->simplePhpParser->parse("<?php\n" . $block),
            static fn (Node $node): bool => $node instanceof FuncCall
                && $node->name instanceof Variable
                && $node->name->name === '__split',
        );
        $args = $call instanceof FuncCall ? $call->getArgs() : [];
        if ($args === []) {
            throw new ShouldNotHappenException('Could not extract Livewire arguments from block: ' . $block);
        }

        return [$args[0]->value, isset($args[1]) ? $args[1]->value : new Array_([])];
    }

    /**
     * @param array<string> $attributes
     */
    private function componentString(string $component, array $attributes): string
    {
        $class = $this->getComponentClass($component);
        $this->referencedClasses[ltrim($class, '\\')] = true;

        $mount = '';
        if (class_exists($class) && method_exists($class, 'mount')) {
            $mountArgs = [];

            $parameters = (new ReflectionClass($class))->getMethod('mount')
                ->getParameters();
            foreach ($parameters as $parameter) {
                $paramName = $parameter->getName();
                if (isset($attributes[$paramName])) {
                    $mountArgs[$paramName] = $attributes[$paramName];
                    unset($attributes[$paramName]);
                    continue;
                }

                // Resolve any additional required arguments

                $paramType = $parameter->getType();
                if (! $paramType instanceof ReflectionNamedType) {
                    continue;
                }

                if ($paramType->allowsNull()) {
                    $mountArgs[$paramName] = 'null';
                    continue;
                }

                $paramClass = $paramType->getName();
                if (class_exists($paramClass) || interface_exists($paramClass)) {
                    $mountArgs[$paramName] = "resolve({$paramClass}::class)";
                    continue;
                }
            }

            if ($mountArgs !== []) {
                $attrString = collect($mountArgs)
                    ->map(fn (mixed $value, string $attribute): string => "{$attribute}: {$value}")
                    ->implode(', ');

                $mount = " \$component->mount({$attrString});";
            }
        }

        $properties = collect($attributes)
            ->map(fn (mixed $value, string $attribute): string => "\$component->{$attribute} = {$value}")
            ->implode('; ');
        if ($properties) {
            $properties = " {$properties};";
        }

        return "\$component = new {$class}();{$mount}{$properties}";
    }

    /**
     * Parameters that configure the tag and never reach the component. Mirrors
     * HandleComponents::isReservedParam().
     */
    private static function isReservedParam(string $key): bool
    {
        return in_array($key, ['lazy', 'defer', 'lazy.bundle', 'defer.bundle', 'wire:ref'], true)
            || str_starts_with($key, '@');
    }

    private function getComponentClass(string $view): string
    {
        $resolvedClass = $this->livewireComponentClassResolver->resolve($view);
        if ($resolvedClass !== null) {
            return $resolvedClass;
        }

        // Unknown to Livewire. Follow the naming convention, so that the
        // resulting class.notFound names the class the author meant.
        try {
            $namespace = Config::string('livewire.class_namespace');
        } catch (InvalidArgumentException) {
            $namespace = 'App\\Livewire';
        }

        // Convert the view string to PascalCase for the class name
        $className = collect(explode('.', $view))
            ->map(fn (string $part): string => Str::studly($part))
            ->implode('\\');

        return "{$namespace}\\{$className}";
    }
}
