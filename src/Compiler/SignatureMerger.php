<?php

declare(strict_types=1);

namespace Bladestan\Compiler;

use Bladestan\NodeAnalyzer\TemplateFilePathResolver;
use Bladestan\ValueObject\MergedSignature;
use Bladestan\ValueObject\TemplateSignature;
use InvalidArgumentException;
use PHPStan\Type\Type;

/**
 * Merges a template's signature with those of the layouts it `@extends`. A
 * child may narrow a parent's type but not widen it.
 *
 * The result is only used to validate call sites; each template is analysed
 * against its own signature.
 *
 * @see \Bladestan\Tests\Compiler\SignatureMergerTest
 */
final class SignatureMerger
{
    private const MAX_EXTENDS_DEPTH = 20;

    /**
     * @var array<string, MergedSignature>
     */
    private array $mergedSignatureCache = [];

    public function __construct(
        private readonly SignatureExtractor $signatureExtractor,
        private readonly TemplateFilePathResolver $templateFilePathResolver,
        private readonly TypeStringValidator $typeStringValidator,
    ) {
    }

    public function mergeForTemplate(string $bladeFilePath): MergedSignature
    {
        return $this->mergedSignatureCache[$bladeFilePath] ??= $this->doMergeForTemplate($bladeFilePath);
    }

    private function doMergeForTemplate(string $bladeFilePath): MergedSignature
    {
        [$chain, $errors, $templateFiles, $candidateFiles] = $this->resolveExtendsChain($bladeFilePath);

        if ($chain === []) {
            // The template could not be read.
            return new MergedSignature(new TemplateSignature([]), $errors, $templateFiles, $candidateFiles);
        }

        $declarations = [];
        foreach ($chain as $template) {
            $declarations[] = [
                'viewName' => $template['viewName'],
                'variables' => $template['signature']->getVariableNames(),
            ];
        }

        if (count($chain) === 1) {
            return new MergedSignature($chain[0]['signature'], $errors, $templateFiles, $candidateFiles, $declarations);
        }

        // chain[0] is the child, so merge from the deepest ancestor up.
        $merged = $chain[count($chain) - 1]['signature'];

        for ($i = count($chain) - 2; $i >= 0; $i--) {
            $childSig = $chain[$i]['signature'];
            $childPath = $chain[$i]['path'];
            $parentPath = $chain[$i + 1]['path'];

            [$merged, $pairErrors] = $this->mergePair($childSig, $merged, $childPath, $parentPath);
            $errors = [...$errors, ...$pairErrors];
        }

        return new MergedSignature($merged, $errors, $templateFiles, $candidateFiles, $declarations);
    }

    /**
     * @return array{TemplateSignature, list<string>} the merged signature and
     *         any covariance-violation errors raised while merging
     */
    private function mergePair(
        TemplateSignature $child,
        TemplateSignature $parent,
        string $childPath,
        string $parentPath,
    ): array {
        $merged = [];
        $errors = [];

        $allVarNames = array_unique([...array_keys($child->variables), ...array_keys($parent->variables)]);

        foreach ($allVarNames as $allVarName) {
            $childHasType = array_key_exists($allVarName, $child->variables);
            $parentHasType = array_key_exists($allVarName, $parent->variables);

            if ($childHasType && ! $parentHasType) {
                $merged[$allVarName] = $child->variables[$allVarName];
                continue;
            }

            if (! $childHasType && $parentHasType) {
                $merged[$allVarName] = $parent->variables[$allVarName];
                continue;
            }

            $childType = $child->variables[$allVarName];
            $parentType = $parent->variables[$allVarName];

            if ($childType === $parentType) {
                $merged[$allVarName] = $childType;
                continue;
            }

            $childParsed = $this->typeStringValidator->resolve($childType);
            $parentParsed = $this->typeStringValidator->resolve($parentType);

            if (! $childParsed instanceof Type || ! $parentParsed instanceof Type) {
                // Invalid types cannot be compared. Keep the child's;
                // ViewCallSiteRule reports it.
                $merged[$allVarName] = $childType;
                continue;
            }

            $childIsSubtype = $parentParsed->isSuperTypeOf($childParsed)
                ->yes();
            $parentIsSubtype = $childParsed->isSuperTypeOf($parentParsed)
                ->yes();

            if ($childIsSubtype) {
                $merged[$allVarName] = $childType;
            } elseif ($parentIsSubtype) {
                $childBasename = basename($childPath);
                $parentBasename = basename($parentPath);
                $errors[] = sprintf(
                    'Template %s declares $%s as %s, but extended template %s declares it as %s. '
                    . 'Child templates may narrow types but not widen them.',
                    $childBasename,
                    $allVarName,
                    $childType,
                    $parentBasename,
                    $parentType,
                );
                // The call site must at least satisfy the parent.
                $merged[$allVarName] = $parentType;
            } else {
                $childBasename = basename($childPath);
                $parentBasename = basename($parentPath);
                $errors[] = sprintf(
                    'Template %s declares $%s as %s, which is incompatible with %s in extended template %s.',
                    $childBasename,
                    $allVarName,
                    $childType,
                    $parentType,
                    $parentBasename,
                );
                $merged[$allVarName] = $childType;
            }
        }

        return [new TemplateSignature($merged, $child->isExplicit || $parent->isExplicit), $errors];
    }

    /**
     * @return array{list<array{path: string, viewName: string|null, signature: TemplateSignature}>, list<string>, list<string>, list<string>}
     *        The chain (the starting template first), errors, the templates read, and
     *        the absent files whose creation would change the chain.
     */
    private function resolveExtendsChain(string $bladeFilePath): array
    {
        $chain = [];
        $errors = [];
        $templateFiles = [];
        $candidateFiles = [];
        $currentPath = $bladeFilePath;
        $currentViewName = null;
        $visited = [];

        for ($depth = 0; $depth < self::MAX_EXTENDS_DEPTH; $depth++) {
            // Prevent infinite loops from circular @extends
            $realPath = realpath($currentPath) ?: $currentPath;
            if (isset($visited[$realPath])) {
                break;
            }

            $visited[$realPath] = true;
            $templateFiles[] = $currentPath;

            $content = @file_get_contents($currentPath);
            if ($content === false) {
                break;
            }

            $signature = $this->signatureExtractor->extract($content);
            $chain[] = [
                'path' => $currentPath,
                'viewName' => $currentViewName,
                'signature' => $signature,
            ];

            $parentViewName = $this->signatureExtractor->findExtends($content);
            if ($parentViewName === null) {
                break;
            }

            try {
                $parentPath = $this->templateFilePathResolver->resolveExistingFilePath($parentViewName);
            } catch (InvalidArgumentException) {
                $candidateFiles = [
                    ...$candidateFiles,
                    ...$this->templateFilePathResolver->candidateFilePathsBefore($parentViewName, null),
                ];

                // Variables the parent requires go unchecked, so report it rather than degrade silently.
                $errors[] = sprintf(
                    'Template %s extends %s, which does not exist.',
                    basename($currentPath),
                    $parentViewName,
                );
                break;
            }

            $candidateFiles = [
                ...$candidateFiles,
                ...$this->templateFilePathResolver->candidateFilePathsBefore($parentViewName, $parentPath),
            ];
            $currentPath = $parentPath;
            $currentViewName = $parentViewName;
        }

        return [$chain, $errors, $templateFiles, $candidateFiles];
    }
}
