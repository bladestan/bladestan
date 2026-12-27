<?php

declare(strict_types=1);

namespace Bladestan\Console\Extraction;

use Bladestan\Compiler\SignatureExtractor;
use Bladestan\Compiler\TypeStringValidator;
use Bladestan\Discovery\VendorDirectory;
use Bladestan\NodeAnalyzer\BladeScopeVariables;
use Bladestan\NodeAnalyzer\TemplateFilePathResolver;
use InvalidArgumentException;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use function array_column;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_values;
use function count;
use function json_encode;
use const JSON_UNESCAPED_SLASHES;

/**
 * Merges the collected render sites into one signature per view and hands them
 * to `bladestan:generate-signatures`.
 *
 * PHPStan has no channel for returning data, so each signature travels as an
 * error whose message is a sentinel followed by JSON.
 *
 * @implements Rule<CollectedDataNode>
 * @see \Bladestan\Tests\Console\Extraction\ViewSignatureCollectedDataRuleTest
 */
final class ViewSignatureCollectedDataRule implements Rule
{
    /**
     * Marks an error as data for GenerateBladeSignaturesCommand.
     *
     * @var string
     */
    public const SENTINEL = '@bladestan-signature-data';

    public function __construct(
        private readonly TemplateFilePathResolver $templateFilePathResolver,
        private readonly TypeStringValidator $typeStringValidator,
        private readonly SignatureExtractor $signatureExtractor,
    ) {
    }

    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    /**
     * @param CollectedDataNode $node
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $freeVariablesBySource = $this->freeVariablesBySource($node);

        /** @var array<string, list<array{view: string, variables: array<string, string>, forwarded: array<string, string>, line: int}>> $sitesByView */
        $sitesByView = [];
        /** @var array<string, array{file: string, line: int}> $locationByView */
        $locationByView = [];

        foreach ($node->get(ViewDataCollector::class) as $file => $collectedPerNode) {
            foreach ($collectedPerNode as $sites) {
                foreach ($sites as $site) {
                    $view = $site['view'];
                    $sitesByView[$view][] = $site;
                    $locationByView[$view] ??= [
                        'file' => $file,
                        'line' => $site['line'],
                    ];
                }
            }
        }

        $errors = [];
        foreach ($sitesByView as $view => $sites) {
            try {
                $templatePath = $this->templateFilePathResolver->resolveExistingFilePath($view);
            } catch (InvalidArgumentException) {
                // No template to write a signature to.
                continue;
            }

            // A package's template is not the project's to annotate.
            if (VendorDirectory::contains($templatePath)) {
                continue;
            }

            $templatePath = realpath($templatePath) ?: $templatePath;
            $inputNames = array_values(array_unique([
                ...($freeVariablesBySource[$templatePath] ?? []),
                ...$this->declaredVariables($templatePath),
            ]));

            $payload = [
                'template' => $templatePath,
                'view' => $view,
                'variables' => $this->mergeSites($sites, $inputNames),
            ];

            $errors[] = RuleErrorBuilder::message(self::SENTINEL . ' ' . json_encode($payload, JSON_UNESCAPED_SLASHES))
                ->file($locationByView[$view]['file'])
                ->line($locationByView[$view]['line'])
                ->identifier('bladestan.generateSignature')
                ->build();
        }

        return $errors;
    }

    /**
     * A signed partial reads nothing undefined, so this is what allows its types to be refreshed.
     *
     * @return list<string>
     */
    private function declaredVariables(string $templatePath): array
    {
        $contents = @file_get_contents($templatePath);
        if ($contents === false) {
            return [];
        }

        return array_values(array_filter(
            $this->signatureExtractor->extract($contents)
                ->getVariableNames(),
            static fn (string $name): bool => ! BladeScopeVariables::isInternal($name),
        ));
    }

    /**
     * @param CollectedDataNode $node
     * @return array<string, list<string>> source template path => variable names
     */
    private function freeVariablesBySource(Node $node): array
    {
        /** @var array<string, array<string, true>> $namesBySource */
        $namesBySource = [];

        foreach ($node->get(TemplateFreeVariableCollector::class) as $collectedPerNode) {
            foreach ($collectedPerNode as $usage) {
                $namesBySource[$usage['source']][$usage['name']] = true;
            }
        }

        $freeBySource = [];
        foreach ($namesBySource as $source => $names) {
            $freeBySource[$source] = array_keys($names);
        }

        return $freeBySource;
    }

    /**
     * Inputs a partial takes from a forwarded scope are included, as `mixed` when no includer has them.
     *
     * @param list<array{view: string, variables: array<string, string>, forwarded: array<string, string>, line: int}> $sites
     * @param list<string> $inputNames
     * @return array<string, string>
     */
    private function mergeSites(array $sites, array $inputNames): array
    {
        $variables = $this->mergeTypeMaps(array_column($sites, 'variables'), count($sites));

        $forwardingMaps = [];
        foreach ($sites as $site) {
            if ($site['forwarded'] !== []) {
                $forwardingMaps[] = $site['forwarded'];
            }
        }

        if ($forwardingMaps !== []) {
            $forwarded = $this->mergeTypeMaps($forwardingMaps, count($forwardingMaps));
            foreach ($inputNames as $inputName) {
                if (array_key_exists($inputName, $variables)) {
                    continue;
                }

                $variables[$inputName] = $forwarded[$inputName] ?? 'mixed';
            }
        }

        return $variables;
    }

    /**
     * Union the types each site gives a variable, adding `null` when some site
     * omits it.
     *
     * `mixed` is dropped when another site has a concrete type, since it would
     * absorb that type and leave nothing to check.
     *
     * @param list<array<string, string>> $maps
     * @return array<string, string>
     */
    private function mergeTypeMaps(array $maps, int $siteCount): array
    {
        /** @var array<string, list<Type>> $typesByName */
        $typesByName = [];
        /** @var array<string, int> $presenceByName */
        $presenceByName = [];

        foreach ($maps as $map) {
            foreach ($map as $name => $type) {
                $typesByName[$name] ??= [];
                $presenceByName[$name] ??= 0;
                $presenceByName[$name]++;

                // The collector already validated these, so null is not
                // expected.
                $typesByName[$name][] = $this->typeStringValidator->resolve($type) ?? new MixedType();
            }
        }

        $merged = [];
        foreach ($typesByName as $name => $types) {
            $concreteTypes = array_values(
                array_filter($types, static fn (Type $type): bool => ! $type instanceof MixedType),
            );

            if ($concreteTypes === []) {
                // `mixed` already covers absence, so no `null` is added.
                $merged[$name] = 'mixed';
                continue;
            }

            $types = $concreteTypes;
            if ($presenceByName[$name] < $siteCount) {
                $types[] = new NullType();
            }

            $merged[$name] = $this->describeType(TypeCombinator::union(...$types));
        }

        return $merged;
    }

    /**
     * The precise description is not always valid PHPDoc, so fall back to a coarser one.
     */
    private function describeType(Type $type): string
    {
        foreach ([VerbosityLevel::precise(), VerbosityLevel::typeOnly()] as $verbosityLevel) {
            $described = $type->describe($verbosityLevel);
            if ($this->typeStringValidator->isValid($described)) {
                return $this->typeStringValidator->qualifyClassNames($described, $type);
            }
        }

        return 'mixed';
    }
}
