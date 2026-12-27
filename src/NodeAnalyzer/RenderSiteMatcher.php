<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\ValueObject\RenderTemplateWithParameters;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;

/**
 * Recognises every call that renders a template, and what it passes. Shared by
 * the call-site rule and the signature generator, so they agree on both.
 */
final class RenderSiteMatcher
{
    public function __construct(
        private readonly LaravelViewFunctionMatcher $laravelViewFunctionMatcher,
        private readonly BladeViewMethodsMatcher $bladeViewMethodsMatcher,
        private readonly MailablesContentMatcher $mailablesContentMatcher,
        private readonly MailSendMatcher $mailSendMatcher,
        private readonly RouteViewMatcher $routeViewMatcher,
        private readonly AnonymousComponentMatcher $anonymousComponentMatcher,
    ) {
    }

    /**
     * @return list<RenderTemplateWithParameters>
     */
    public function match(Node $node, Scope $scope): array
    {
        return match (true) {
            $node instanceof FuncCall => $this->laravelViewFunctionMatcher->match($node, $scope),
            $node instanceof StaticCall => [
                ...$this->laravelViewFunctionMatcher->match($node, $scope),
                ...$this->matchMethod($node, $scope),
            ],
            $node instanceof MethodCall => $this->matchMethod($node, $scope),
            $node instanceof New_ => [
                ...$this->mailablesContentMatcher->match($node, $scope),
                ...$this->anonymousComponentMatcher->match($node, $scope),
            ],
            default => [],
        };
    }

    /**
     * @return list<RenderTemplateWithParameters>
     */
    private function matchMethod(MethodCall|StaticCall $call, Scope $scope): array
    {
        return [
            ...$this->bladeViewMethodsMatcher->match($call, $scope),
            ...$this->mailSendMatcher->match($call, $scope),
            ...$this->routeViewMatcher->match($call, $scope),
        ];
    }
}
