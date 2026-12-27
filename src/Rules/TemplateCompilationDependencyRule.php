<?php

declare(strict_types=1);

namespace Bladestan\Rules;

use Bladestan\PhpParser\BladeTemplateParser;
use Bladestan\PHPStan\BladeEnvironmentValueExtension;
use PhpParser\Node;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;

/**
 * Declares what a template was compiled from to PHPStan's result cache, on
 * behalf of the parser. Never reports anything.
 *
 * @implements Rule<FileNode>
 * @see \Bladestan\Tests\PHPStan\DependencyTrackingTest
 */
final class TemplateCompilationDependencyRule implements Rule
{
    public function getNodeType(): string
    {
        return FileNode::class;
    }

    /**
     * @param Scope&DependencyTracker $scope
     * @return array{}
     */
    public function processNode(Node $node, Scope $scope): array
    {
        // FileNode adopts the attributes of the file's first statement, which
        // is where the parser recorded the dependencies.
        $dependencies = $node->getAttribute(BladeTemplateParser::DEPENDENCIES_ATTRIBUTE);
        if (! is_array($dependencies)) {
            return [];
        }

        foreach ((array) ($dependencies['classes'] ?? []) as $class) {
            if (is_string($class)) {
                $scope->trackClassDependency($class);
            }
        }

        foreach ((array) ($dependencies['environment'] ?? []) as $key) {
            if (is_string($key)) {
                $scope->trackValueDependency(BladeEnvironmentValueExtension::class, $key);
            }
        }

        return [];
    }
}
