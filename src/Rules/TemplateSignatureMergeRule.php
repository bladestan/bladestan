<?php

declare(strict_types=1);

namespace Bladestan\Rules;

use Bladestan\Compiler\SignatureMerger;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports conflicts between a template's signature and those it `@extends`,
 * once on the template rather than at every call site.
 *
 * @implements Rule<FileNode>
 * @see \Bladestan\Tests\Rules\TemplateSignatureMergeRuleTest
 */
final class TemplateSignatureMergeRule implements Rule
{
    private const TEMPLATE_SUFFIX = '.blade.php';

    public function __construct(
        private readonly SignatureMerger $signatureMerger,
    ) {
    }

    public function getNodeType(): string
    {
        return FileNode::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $filePath = $scope->getFile();
        if (! str_ends_with($filePath, self::TEMPLATE_SUFFIX)) {
            return [];
        }

        $errors = [];
        foreach ($this->signatureMerger->mergeForTemplate($filePath)->errors as $mergeError) {
            // Applies to the template as a whole, so no line is more right than the first.
            $errors[] = RuleErrorBuilder::message($mergeError)
                ->identifier('bladestan.signatureMerge')
                ->line(1)
                ->build();
        }

        return $errors;
    }
}
