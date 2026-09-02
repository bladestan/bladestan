<?php

declare(strict_types=1);

namespace Bladestan\Rules;

use Bladestan\PhpParser\BladeTemplateParser;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports the failures BladeTemplateParser recorded. A template that fails to
 * compile has nothing to analyse and would otherwise look clean.
 *
 * @implements Rule<FileNode>
 * @see \Bladestan\Tests\Rules\TemplateCompilationErrorRuleTest
 */
final class TemplateCompilationErrorRule implements Rule
{
    public function getNodeType(): string
    {
        return FileNode::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        // FileNode adopts the attributes of the file's first statement, which
        // is where the parser recorded the failures.
        $failures = $node->getAttribute(BladeTemplateParser::COMPILATION_ERRORS_ATTRIBUTE);
        if (! is_array($failures)) {
            return [];
        }

        $errors = [];
        foreach ($failures as $failure) {
            if (! is_array($failure) || ! is_string($failure['message'] ?? null)) {
                continue;
            }

            $identifier = is_string($failure['identifier'] ?? null)
                ? $failure['identifier']
                : 'bladestan.compilation';

            // Applies to the template as a whole, so no line is more right than the first.
            $errors[] = RuleErrorBuilder::message($failure['message'])
                ->identifier($identifier)
                ->line(1)
                ->build();
        }

        return $errors;
    }
}
