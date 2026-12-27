<?php

declare(strict_types=1);

namespace Bladestan\Compiler;

use Bladestan\Blade\PhpLineToTemplateLineResolver;
use Bladestan\Exception\ShouldNotHappenException;
use Bladestan\PhpParser\ArrayStringToArrayConverter;
use Bladestan\PhpParser\NodeVisitor\AddLoopVarTypeToForeachNodeVisitor;
use Bladestan\PhpParser\NodeVisitor\AddSlotsToAnonymousComponentData;
use Bladestan\PhpParser\NodeVisitor\DeleteInlineHTML;
use Bladestan\PhpParser\NodeVisitor\RemoveBladeVariableVariableLoops;
use Bladestan\PhpParser\NodeVisitor\RemoveLivewireCompilerArtifacts;
use Bladestan\PhpParser\NodeVisitor\TransformEach;
use Bladestan\PhpParser\NodeVisitor\TransformIncludes;
use Bladestan\PhpParser\NodeVisitor\TransformIncludesToViewCalls;
use Bladestan\PhpParser\SimplePhpParser;
use Bladestan\PHPStan\BladeEnvironmentValueExtension;
use Bladestan\ValueObject\PhpFileContentsWithLineMap;
use Bladestan\ValueObject\TemplateSignature;
use Illuminate\View\AnonymousComponent;
use Illuminate\View\Compilers\BladeCompiler;
use InvalidArgumentException;
use PhpParser\Comment\Doc;
use PhpParser\Error as ParserError;
use PhpParser\Node;
use PhpParser\Node\Stmt\Nop;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use PHPStan\Type\Type;
use ReflectionClass;
use ReflectionNamedType;
use Throwable;

final class BladeToPHPCompiler
{
    /**
     * @see https://regex101.com/r/B3BbxW/1
     * @var string
     */
    private const BACKED_COMPONENT_REGEX = '/if \(isset\(\$component\)\).+?\$component = (.*?)::resolve\((\[(?:.*?)?\]) \+ \(isset\(\$attributes\).+?\$component->withAttributes\(\[.*?\]\);/s';

    /**
     * @see https://regex101.com/r/mt3PUM/1
     * @var string
     */
    private const COMPONENT_END_REGEX = '/echo \$__env->renderComponent\(\);.+?unset\(\$__componentOriginal.+?}/s';

    /**
     * @var string
     */
    private const MAIL_COMPONENT_VIEW_REGEX = "/^\\\$__env->getContainer\(\)->make\(.+\)->make\(('mail::[^']+')\)$/";

    /**
     * @var list<array{0: string, 1: string}>
     */
    private array $errors = [];

    /**
     * @var array<string, Type>
     */
    private readonly array $shared;

    public function __construct(
        private readonly BladeCompiler $bladeCompiler,
        private readonly Standard $printerStandard,
        private readonly ViewDataResolver $viewDataResolver,
        private readonly PhpLineToTemplateLineResolver $phpLineToTemplateLineResolver,
        private readonly ArrayStringToArrayConverter $arrayStringToArrayConverter,
        private readonly FileNameAndLineNumberAddingPreCompiler $fileNameAndLineNumberAddingPreCompiler,
        private readonly LivewireTagCompiler $livewireTagCompiler,
        private readonly SimplePhpParser $simplePhpParser,
        private readonly SignatureExtractor $signatureExtractor,
        private readonly ComponentScopeResolver $componentScopeResolver,
        private readonly TypeStringValidator $typeStringValidator,
    ) {
        $this->shared = $this->viewDataResolver->shared();
    }

    /**
     * @param string $resolvedTemplateFilePath Absolute path to the .blade.php file
     * @param string $viewName Laravel view name (e.g. 'welcome', 'layouts.app')
     * @param list<string> $otherViewNames Further names the template can be rendered under (e.g. 'layouts::app')
     */
    public function compileStandalone(
        string $resolvedTemplateFilePath,
        string $viewName,
        array $otherViewNames = [],
    ): PhpFileContentsWithLineMap {
        $this->errors = [];

        $fileContents = @file_get_contents($resolvedTemplateFilePath);
        if ($fileContents === false) {
            $this->errors[] = ["Cannot read file: {$resolvedTemplateFilePath}", 'bladestan.io'];

            return new PhpFileContentsWithLineMap(
                "<?php\n",
                [],
                $this->errors,
            );
        }

        // The signature is re-emitted as @var annotations below, so strip it
        // here. Stripped blocks leave blank lines to keep line numbers intact.
        $templateSignature = $this->signatureExtractor->extract($fileContents);
        $declaredComponentClass = $this->signatureExtractor->extractComponentClass($fileContents);
        if ($this->signatureExtractor->countExplicitSignatures($fileContents) > 1) {
            $this->errors[] = [
                'Multiple @bladestan-signature docblocks found; a template may declare only one. '
                . 'The first is used and the rest are ignored. Remove the extra blocks.',
                'bladestan.signature',
            ];
        }

        $this->reportSignatureProblems($fileContents, $templateSignature);

        $fileContents = $this->signatureExtractor->stripSignatureBlock($fileContents, preserveLineCount: true);
        $fileContents = $this->signatureExtractor->stripImplicitSignatureBlock($fileContents, preserveLineCount: true);

        // Parent requirements are enforced at the child's call sites by merging signatures.
        $fileContents = $this->signatureExtractor->stripExtends($fileContents, preserveLineCount: true);

        // Read before compiling, which consumes the @props directive.
        $componentScope = $this->componentScopeResolver->resolve(
            $viewName,
            $fileContents,
            $declaredComponentClass,
            $templateSignature->getVariableType('this'),
            $otherViewNames,
        );
        $this->errors = [...$this->errors, ...$this->componentScopeResolver->getErrors()];

        // Composers are registered by name, and the template may be rendered under any of its names.
        $viewNames = [$viewName, ...$otherViewNames];
        $viewData = [];
        foreach ($viewNames as $name) {
            $viewData += $this->getViewData($name);
        }

        $phpCode = "<?php\n\n" . $this->compile($resolvedTemplateFilePath, $fileContents);
        $phpCode = $this->resolveComponents($phpCode);

        $phpCode = $this->decoratePhpContentStandalone($phpCode, $templateSignature, $viewData, $componentScope);

        $phpLinesToTemplateLines = $this->phpLineToTemplateLineResolver->resolve($phpCode);

        // Inputs PHPStan cannot see for itself: classes read through native
        // reflection, and application configuration.
        $classDependencies = array_values(array_unique([
            ...$this->componentScopeResolver->getConsultedClasses(),
            ...$this->livewireTagCompiler->getReferencedClasses(),
        ]));

        return new PhpFileContentsWithLineMap(
            $phpCode,
            $phpLinesToTemplateLines,
            $this->errors,
            $classDependencies,
            [
                BladeEnvironmentValueExtension::COMPILER,
                BladeEnvironmentValueExtension::SHARED,
                ...array_map(BladeEnvironmentValueExtension::composerKey(...), $viewNames),
            ],
        );
    }

    /**
     * The docblock is stripped, so PHPStan does not get to report these.
     */
    private function reportSignatureProblems(string $fileContents, TemplateSignature $templateSignature): void
    {
        foreach ($this->signatureExtractor->findUnreadableVarTags($fileContents) as $tag) {
            $this->errors[] = [
                sprintf('The signature contains "%s", which declares no variable. Write it as "@var Type $name".', $tag),
                'bladestan.signature',
            ];
        }

        foreach ($templateSignature->variables as $name => $typeString) {
            $type = $this->typeStringValidator->resolve($typeString);
            if ($type instanceof Type && ! $this->typeStringValidator->isUnresolvable($type)) {
                continue;
            }

            $this->errors[] = [
                sprintf(
                    $type instanceof Type
                        ? 'The signature declares $%s as %s, which contains an unresolvable type.'
                        : 'The signature declares $%s as %s, which is not a valid PHPDoc type.',
                    $name,
                    $typeString,
                ),
                'bladestan.invalidSignatureType',
            ];
        }
    }

    /**
     * @return array<string, Type>
     */
    private function getViewData(string $viewName): array
    {
        try {
            return $this->viewDataResolver->composed($viewName);
        } catch (Throwable $throwable) {
            // A composer for every view fails once per name the template has.
            $error = [$throwable->getMessage(), 'bladestan.data'];
            if (! in_array($error, $this->errors, true)) {
                $this->errors[] = $error;
            }

            return [];
        }
    }

    private function compile(string $filePath, string $fileContents): string
    {
        $fileContents = $this->fileNameAndLineNumberAddingPreCompiler
            ->completeLineCommentsToBladeContents($filePath, $fileContents);

        $rawPhpContent = '';
        try {
            /** @throws InvalidArgumentException */
            $compiledBlade = $this->bladeCompiler->compileString($fileContents);
            $stmts = $this->traverseStmtsWithVisitors($compiledBlade, [
                new RemoveLivewireCompilerArtifacts(),
                new RemoveBladeVariableVariableLoops(),
                new DeleteInlineHTML(),
                new AddLoopVarTypeToForeachNodeVisitor(),
                new TransformEach(),
                new TransformIncludes(),
            ]);
            // Separate traversal: TransformEach/TransformIncludes produce the
            // `echo $__env->make(...)->render()` statements this visitor matches.
            $stmts = $this->traverseNodesWithVisitors($stmts, [
                new TransformIncludesToViewCalls(),
                new AddSlotsToAnonymousComponentData(),
            ]);
            $rawPhpContent = $this->printerStandard->prettyPrint($stmts) . "\n";
        } catch (ParserError) {
            $relativeFilePath = $this->fileNameAndLineNumberAddingPreCompiler->getRelativePath($filePath);
            $this->errors[] = ["View [{$relativeFilePath}] contains syntax errors.", 'bladestan.parsing'];
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->errors[] = [$invalidArgumentException->getMessage(), 'bladestan.missing'];
        }

        return $this->livewireTagCompiler->replace($rawPhpContent);
    }

    private function resolveComponents(string $rawPhpContent): string
    {
        preg_match_all(self::BACKED_COMPONENT_REGEX, $rawPhpContent, $components, PREG_SET_ORDER);
        foreach ($components as $component) {
            $class = $component[1];
            $arrayString = trim($component[2], ' ,');
            $attributes = $this->convertComponentData($arrayString, $class);

            // Laravel passes a mail component as a view instead of by name. Its namespace only exists while a mail is
            // being rendered, so looking the view up would report it as missing.
            if (isset($attributes['view'])
                && is_a($class, AnonymousComponent::class, true)
                && preg_match(self::MAIL_COMPONENT_VIEW_REGEX, $attributes['view'], $mailView) === 1
            ) {
                $attributes['view'] = $mailView[1];
            }

            // Resolve any additional required arguments
            if (class_exists($class) && method_exists($class, '__construct')) {
                $parameters = (new ReflectionClass($class))->getMethod('__construct')
                    ->getParameters();
                foreach ($parameters as $parameter) {
                    if ($parameter->isDefaultValueAvailable()) {
                        continue;
                    }

                    $paramName = $parameter->getName();
                    if (isset($attributes[$paramName])) {
                        continue;
                    }

                    $paramType = $parameter->getType();
                    if (! $paramType instanceof ReflectionNamedType) {
                        continue;
                    }

                    if ($paramType->allowsNull()) {
                        $attributes[$paramName] = 'null';
                        continue;
                    }

                    $paramClass = $paramType->getName();
                    if (class_exists($paramClass) || interface_exists($paramClass)) {
                        $attributes[$paramName] = "resolve({$paramClass}::class)";
                        continue;
                    }
                }
            }

            $attrString = collect($attributes)
                ->map(fn (string $value, string $attribute): string => "{$attribute}: {$value}")
                ->implode(', ');
            $rawPhpContent = str_replace($component[0], "\$component = new {$class}({$attrString});", $rawPhpContent);
        }

        return preg_replace(
            self::COMPONENT_END_REGEX,
            '',
            $rawPhpContent
        ) ?? throw new ShouldNotHappenException('preg_replace error');
    }

    /**
     * The array is located with a regular expression, so an unusual attribute value can cut it short.
     *
     * @return array<string>
     */
    private function convertComponentData(string $arrayString, string $component): array
    {
        try {
            /** @throws ParserError */
            return $this->arrayStringToArrayConverter->convert($arrayString);
        } catch (ParserError) {
            $this->errors[] = ["Unable to read the data passed to component [{$component}].", 'bladestan.parsing'];

            return [];
        }
    }

    /**
     * The first source to declare a name wins: signature, component scope, view composers, shared data.
     *
     * @param array<string, Type> $viewData Additional types from view composers
     * @param array<string, string> $componentScope Variables Blade adds to a component body
     */
    private function decoratePhpContentStandalone(
        string $phpCode,
        TemplateSignature $templateSignature,
        array $viewData,
        array $componentScope,
    ): string {
        $varNops = [];
        $declared = [];

        foreach ($templateSignature->variables as $name => $type) {
            $nop = new Nop();
            $nop->setDocComment(new Doc("/** @var {$type} \${$name} */"));
            $varNops[] = $nop;
            $declared[$name] = true;
        }

        foreach ($componentScope as $name => $type) {
            if (isset($declared[$name])) {
                continue;
            }

            $nop = new Nop();
            $nop->setDocComment(new Doc("/** @var {$type} \${$name} */"));
            $varNops[] = $nop;
            $declared[$name] = true;
        }

        foreach ($viewData as $name => $type) {
            if (isset($declared[$name])) {
                continue;
            }

            $typeStr = $this->typeStringValidator->describe($type);
            $nop = new Nop();
            $nop->setDocComment(new Doc("/** @var {$typeStr} \${$name} */"));
            $varNops[] = $nop;
            $declared[$name] = true;
        }

        foreach ($this->shared as $name => $type) {
            if (isset($declared[$name])) {
                continue;
            }

            $typeStr = $this->typeStringValidator->describe($type);
            $nop = new Nop();
            $nop->setDocComment(new Doc("/** @var {$typeStr} \${$name} */"));
            $varNops[] = $nop;
            $declared[$name] = true;
        }

        $stmts = [...$varNops, ...$this->simplePhpParser->parse($phpCode)];

        return $this->printerStandard->prettyPrintFile($stmts) . PHP_EOL;
    }

    /**
     * @param NodeVisitorAbstract[] $nodeVisitors
     * @return Node[]
     * @throws ParserError
     */
    private function traverseStmtsWithVisitors(string $phpCode, array $nodeVisitors): array
    {
        /** @throws ParserError */
        $stmts = $this->simplePhpParser->parse($phpCode);

        return $this->traverseNodesWithVisitors($stmts, $nodeVisitors);
    }

    /**
     * @param Node[] $stmts
     * @param NodeVisitorAbstract[] $nodeVisitors
     * @return Node[]
     */
    private function traverseNodesWithVisitors(array $stmts, array $nodeVisitors): array
    {
        $nodeTraverser = new NodeTraverser();
        foreach ($nodeVisitors as $nodeVisitor) {
            $nodeTraverser->addVisitor($nodeVisitor);
        }

        return $nodeTraverser->traverse($stmts);
    }
}
