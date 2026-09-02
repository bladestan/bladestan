<?php

declare(strict_types=1);

namespace Bladestan\PhpParser\NodeVisitor;

use Bladestan\Blade\TemplateLineMap;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

/**
 * Rewrites node line numbers from compiled PHP to template lines, which is
 * where PHPStan takes an error's line from.
 *
 * File positions still refer to the compiled source. Only `--fix` uses them,
 * and it cannot rewrite a template anyway.
 */
final class TemplateLineNumberNodeVisitor extends NodeVisitorAbstract
{
    public function __construct(
        private readonly TemplateLineMap $templateLineMap,
    ) {
    }

    public function enterNode(Node $node): ?Node
    {
        $startLine = $node->getStartLine();
        if ($startLine > 0) {
            $node->setAttribute('startLine', $this->templateLineMap->templateLine($startLine));
        }

        $endLine = $node->getEndLine();
        if ($endLine > 0) {
            $node->setAttribute('endLine', $this->templateLineMap->templateLine($endLine));
        }

        return null;
    }
}
