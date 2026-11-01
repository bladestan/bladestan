<?php

declare(strict_types=1);

namespace Bladestan\Compiler;

use Bladestan\ValueObject\TemplateSignature;
use PHPStan\PhpDocParser\Ast\PhpDoc\InvalidTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocTagNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\VarTagValueNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use PHPStan\PhpDocParser\Printer\Printer;

/**
 * Reads a template's signature: the `@bladestan-signature` docblock, or else
 * the first docblock before any template code.
 *
 * @see \Bladestan\Tests\Compiler\SignatureExtractorTest
 */
final class SignatureExtractor
{
    /**
     * Group 1 is the docblock itself. The marker may follow a description.
     */
    private const EXPLICIT_SIGNATURE_REGEX = '/@php\s*\n\s*(\/\*\*(?:(?!\*\/)[\s\S])*?@bladestan-signature\b[\s\S]*?\*\/)\s*\n\s*@endphp/';

    /**
     * For when the `@php` block also contains other code.
     */
    private const EXPLICIT_SIGNATURE_DOCBLOCK_REGEX = '/\/\*\*(?:(?!\*\/)[\s\S])*?@bladestan-signature\b[\s\S]*?\*\//';

    /**
     * Also consumes the newline the generator writes after `@endphp`, which
     * would otherwise pile up each time a signature is regenerated.
     */
    private const STRIP_EXPLICIT_SIGNATURE_REGEX = '/@php\s*\n\s*\/\*\*(?:(?!\*\/)[\s\S])*?@bladestan-signature\b[\s\S]*?\*\/\s*\n\s*@endphp\n?/';

    /**
     * Recovers the name and type of a @var that PHPStan's parser rejects.
     * Cannot handle a `$` inside the type.
     */
    private const VAR_TAG_REGEX = '/@var\s+(.+?)\s+\$([a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)/';

    /**
     * The implicit signature. Only Blade comments and `@extends` may come
     * before it, which `\K` leaves out of the match so that they are not stripped.
     */
    private const FIRST_PHP_DOCBLOCK_REGEX = '/\A\s*(?:(?:{{--.*?--}}|@extends\s*(?<arguments>\((?:[^()]++|(?&arguments))*+\)))\s*)*\K@php\s*\n(?<docblock>\s*\/\*\*.*?\*\/)\s*\n\s*@endphp/s';

    /**
     * @see https://regex101.com/r/hN7qR3/1
     */
    private const EXTENDS_REGEX = '/@extends\s*\(\s*[\'"]([^\'"]+)[\'"]\s*\)/';

    /**
     * For a component whose `render()` returns a view its name does not lead to.
     */
    private const COMPONENT_TAG = '@bladestan-component';

    private readonly Lexer $phpDocLexer;

    private readonly PhpDocParser $phpDocParser;

    private readonly Printer $phpDocPrinter;

    private readonly BladeInertRegionMasker $bladeInertRegionMasker;

    private readonly PropsDirectiveExtractor $propsDirectiveExtractor;

    /**
     * Builds its own parser because it is also used outside PHPStan's
     * container, by the artisan command.
     */
    public function __construct()
    {
        $parserConfig = new ParserConfig([]);
        $constExprParser = new ConstExprParser($parserConfig);
        $this->phpDocLexer = new Lexer($parserConfig);
        $this->phpDocParser = new PhpDocParser(
            $parserConfig,
            new TypeParser($parserConfig, $constExprParser),
            $constExprParser,
        );
        $this->phpDocPrinter = new Printer();
        $this->bladeInertRegionMasker = new BladeInertRegionMasker();
        $this->propsDirectiveExtractor = new PropsDirectiveExtractor();
    }

    public function extract(string $bladeContent): TemplateSignature
    {
        $bladeContent = $this->bladeInertRegionMasker->mask($bladeContent);

        $explicit = $this->extractExplicitSignature($bladeContent);
        if ($explicit instanceof TemplateSignature) {
            return $explicit;
        }

        $implicit = $this->extractImplicitSignature($bladeContent);
        if ($implicit instanceof TemplateSignature) {
            return $implicit;
        }

        return new TemplateSignature([]);
    }

    /**
     * The class named with `@bladestan-component`, without a leading backslash.
     * Not part of {@see TemplateSignature}, since it does not concern callers.
     */
    public function extractComponentClass(string $bladeContent): ?string
    {
        $docblock = $this->signatureDocblock($this->bladeInertRegionMasker->mask($bladeContent));
        if ($docblock === null) {
            return null;
        }

        return $this->componentClassIn($docblock);
    }

    /**
     * The `@var` tags of the signature that no variable could be read from.
     *
     * @return list<string>
     */
    public function findUnreadableVarTags(string $bladeContent): array
    {
        $docblock = $this->signatureDocblock($this->bladeInertRegionMasker->mask($bladeContent));
        if ($docblock === null) {
            return [];
        }

        $phpDocNode = $this->phpDocParser->parse(new TokenIterator($this->phpDocLexer->tokenize($docblock)));

        $unreadable = [];
        foreach ($phpDocNode->getTagsByName('@var') as $phpDocTagNode) {
            if ($this->variablesIn($phpDocTagNode) === []) {
                $unreadable[] = trim('@var ' . $phpDocTagNode->value);
            }
        }

        return $unreadable;
    }

    /**
     * @return string|null The view name of the parent template, or null if no @extends found
     */
    public function findExtends(string $bladeContent): ?string
    {
        // Blade ignores @extends in comments, @verbatim and @php blocks.
        $bladeContent = $this->bladeInertRegionMasker->mask($bladeContent, maskPhpBlocks: true);

        if (preg_match(self::EXTENDS_REGEX, $bladeContent, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * @param bool $preserveLineCount Leave blank lines in its place, so error lines still match the template
     */
    public function stripSignatureBlock(string $bladeContent, bool $preserveLineCount = false): string
    {
        $stripped = $this->stripMatch(self::STRIP_EXPLICIT_SIGNATURE_REGEX, $bladeContent, $preserveLineCount);
        if ($stripped !== $bladeContent) {
            return $stripped;
        }

        $stripped = $this->stripMatch(self::EXPLICIT_SIGNATURE_DOCBLOCK_REGEX, $bladeContent, $preserveLineCount);
        if ($stripped !== $bladeContent) {
            return $stripped;
        }

        return $bladeContent;
    }

    public function hasExplicitSignature(string $bladeContent): bool
    {
        $bladeContent = $this->bladeInertRegionMasker->mask($bladeContent);

        return preg_match(self::EXPLICIT_SIGNATURE_DOCBLOCK_REGEX, $bladeContent) === 1;
    }

    /**
     * Only the first is used. The count is there so that extra ones can be reported.
     */
    public function countExplicitSignatures(string $bladeContent): int
    {
        $bladeContent = $this->bladeInertRegionMasker->mask($bladeContent);

        return (int) preg_match_all(self::EXPLICIT_SIGNATURE_DOCBLOCK_REGEX, $bladeContent);
    }

    public function stripImplicitSignatureBlock(string $bladeContent, bool $preserveLineCount = false): string
    {
        if (preg_match(self::FIRST_PHP_DOCBLOCK_REGEX, $this->bladeInertRegionMasker->mask($bladeContent), $matches) !== 1) {
            return $bladeContent;
        }

        if (! $this->isImplicitSignatureDocblock($matches['docblock'])) {
            return $bladeContent;
        }

        return $this->stripMatch(self::FIRST_PHP_DOCBLOCK_REGEX, $bladeContent, $preserveLineCount);
    }

    /**
     * A dynamic `@extends($var)` is left alone. Static ones are enforced by merging signatures.
     */
    public function stripExtends(string $bladeContent, bool $preserveLineCount = false): string
    {
        return $this->stripMatch(self::EXTENDS_REGEX, $bladeContent, $preserveLineCount, -1, maskPhp: true);
    }

    /**
     * Offsets come from the masked content, which lines up with the original.
     *
     * @param int $limit Maximum number of matches to strip, or -1 for all.
     * @param bool $maskPhp Also ignore matches inside `@php` blocks
     */
    private function stripMatch(
        string $pattern,
        string $bladeContent,
        bool $preserveLineCount,
        int $limit = 1,
        bool $maskPhp = false,
    ): string {
        $masked = $this->bladeInertRegionMasker->mask($bladeContent, maskPhpBlocks: $maskPhp);

        if (preg_match_all($pattern, $masked, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) < 1) {
            return $bladeContent;
        }

        /** @var list<array{string, int}> $wholeMatches */
        $wholeMatches = array_column($matches, 0);
        if ($limit >= 0) {
            $wholeMatches = array_slice($wholeMatches, 0, $limit);
        }

        foreach (array_reverse($wholeMatches) as [$matchText, $offset]) {
            $replacement = $preserveLineCount ? str_repeat("\n", substr_count($matchText, "\n")) : '';
            $bladeContent = substr_replace($bladeContent, $replacement, $offset, strlen($matchText));
        }

        return $bladeContent;
    }

    /**
     * Hashed for the result cache, so that editing a template's body does not re-analyse its callers.
     */
    public function extractSignatureRelevantContent(string $bladeContent): string
    {
        // The signature sits inside a @php block, where directives are inert,
        // so the two are read from differently masked content.
        $signatureMasked = $this->bladeInertRegionMasker->mask($bladeContent);
        $directiveMasked = $this->bladeInertRegionMasker->mask($bladeContent, maskPhpBlocks: true);

        $slices = [];

        if (preg_match(self::EXPLICIT_SIGNATURE_DOCBLOCK_REGEX, $signatureMasked, $matches) === 1) {
            $slices[] = $matches[0];
        } elseif (preg_match(self::FIRST_PHP_DOCBLOCK_REGEX, $signatureMasked, $matches) === 1) {
            $slices[] = $matches['docblock'];
        }

        if (preg_match_all(self::EXTENDS_REGEX, $directiveMasked, $matches) > 0) {
            $slices = [...$slices, ...$matches[0]];
        }

        $slices = [...$slices, ...$this->propsDirectiveExtractor->all($directiveMasked)];

        return implode("\n", $slices);
    }

    private function extractExplicitSignature(string $bladeContent): ?TemplateSignature
    {
        if (preg_match(self::EXPLICIT_SIGNATURE_REGEX, $bladeContent, $matches) === 1) {
            $variables = $this->extractVarTags($matches[1]);
            return new TemplateSignature($variables, isExplicit: true);
        }

        if (preg_match(self::EXPLICIT_SIGNATURE_DOCBLOCK_REGEX, $bladeContent, $matches) === 1) {
            $variables = $this->extractVarTags($matches[0]);
            return new TemplateSignature($variables, isExplicit: true);
        }

        return null;
    }

    private function extractImplicitSignature(string $bladeContent): ?TemplateSignature
    {
        if (preg_match(self::FIRST_PHP_DOCBLOCK_REGEX, $bladeContent, $matches) !== 1) {
            return null;
        }

        $docblock = $matches['docblock'];
        $variables = $this->extractVarTags($docblock);

        if ($variables === []) {
            return null;
        }

        return new TemplateSignature($variables, isExplicit: false);
    }

    private function signatureDocblock(string $maskedContent): ?string
    {
        if (preg_match(self::EXPLICIT_SIGNATURE_DOCBLOCK_REGEX, $maskedContent, $matches) === 1) {
            return $matches[0];
        }

        if (preg_match(self::FIRST_PHP_DOCBLOCK_REGEX, $maskedContent, $matches) === 1
            && $this->isImplicitSignatureDocblock($matches['docblock'])
        ) {
            return $matches['docblock'];
        }

        return null;
    }

    private function isImplicitSignatureDocblock(string $docblock): bool
    {
        return $this->extractVarTags($docblock) !== [] || $this->componentClassIn($docblock) !== null;
    }

    private function componentClassIn(string $docblock): ?string
    {
        $phpDocNode = $this->phpDocParser->parse(new TokenIterator($this->phpDocLexer->tokenize($docblock)));

        foreach ($phpDocNode->getTagsByName(self::COMPONENT_TAG) as $phpDocTagNode) {
            // The class name is the first word; anything after it is a description.
            $class = ltrim(strtok(trim((string) $phpDocTagNode->value), " \t") ?: '', '\\');
            if ($class !== '') {
                return $class;
            }
        }

        return null;
    }

    /**
     * An unparsable type is still recovered, by regex, so that it can be reported.
     *
     * @return array<string, string> Variable name => type string
     */
    private function extractVarTags(string $docblock): array
    {
        $tokens = new TokenIterator($this->phpDocLexer->tokenize($docblock));
        $phpDocNode = $this->phpDocParser->parse($tokens);

        $variables = [];
        foreach ($phpDocNode->getTagsByName('@var') as $phpDocTagNode) {
            // A tag that parses wins over one that had to be recovered.
            $variables = $phpDocTagNode->value instanceof VarTagValueNode
                ? [...$variables, ...$this->variablesIn($phpDocTagNode)]
                : $variables + $this->variablesIn($phpDocTagNode);
        }

        return $variables;
    }

    /**
     * @return array<string, string> Variable name => type string
     */
    private function variablesIn(PhpDocTagNode $phpDocTagNode): array
    {
        $value = $phpDocTagNode->value;
        if ($value instanceof VarTagValueNode) {
            $name = ltrim($value->variableName, '$');

            return $name === '' ? [] : [
                $name => $this->phpDocPrinter->print($value->type),
            ];
        }

        return $value instanceof InvalidTagValueNode
            ? $this->extractVarTagsByRegex('@var ' . $value->value)
            : [];
    }

    /**
     * @return array<string, string> Variable name => type string
     */
    private function extractVarTagsByRegex(string $docblock): array
    {
        if (preg_match_all(self::VAR_TAG_REGEX, $docblock, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }

        $variables = [];
        foreach ($matches as $match) {
            $variables[$match[2]] = trim($match[1]);
        }

        return $variables;
    }
}
