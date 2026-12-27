<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\ValueObject\RenderTemplateWithParameters;
use Bladestan\ValueObject\ResolvedParameters;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Message;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\ObjectType;

final class MailablesContentMatcher
{
    /**
     * Content's constructor parameters that name a view, by position.
     */
    private const VIEW_PARAMETERS = ['view', 'html', 'text', 'markdown'];

    public function __construct(
        private readonly ViewDataParametersAnalyzer $viewDataParametersAnalyzer,
        private readonly MagicViewWithCallParameterResolver $magicViewWithCallParameterResolver,
        private readonly ClassPropertiesResolver $classPropertiesResolver,
        private readonly ViewNameResolver $viewNameResolver,
    ) {
    }

    /**
     * @return list<RenderTemplateWithParameters>
     */
    public function match(New_ $new, Scope $scope): array
    {
        if (! $new->class instanceof Name || (string) $new->class !== Content::class) {
            return [];
        }

        // The with: argument adds to any ->with() data, and wins on a name collision.
        $data = $this->viewDataParametersAnalyzer->resolveArgument($new, 4, 'with', $scope)
            ->withFallback($this->magicViewWithCallParameterResolver->resolve($new, $scope));

        // A mailable passes its public properties to the view.
        $classReflection = $scope->getClassReflection();
        if ($classReflection instanceof ClassReflection && $classReflection->is(Mailable::class)) {
            $data = $data->withFallback(
                new ResolvedParameters($this->classPropertiesResolver->resolve($classReflection, $scope)),
            );
        }

        $data = $data->withFallback(new ResolvedParameters([
            'message' => new ObjectType(Message::class),
        ]));

        $templates = [];
        foreach (self::VIEW_PARAMETERS as $position => $name) {
            $arg = CallArguments::find($new, $position, $name);
            foreach ($this->viewNameResolver->resolve($arg, $scope) as $viewName) {
                $templates[] = RenderTemplateWithParameters::fromResolved($viewName, $data, ['message']);
            }
        }

        return $templates;
    }
}
