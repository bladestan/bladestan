<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\ValueObject\RenderTemplateWithParameters;
use Bladestan\ValueObject\ResolvedParameters;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;

/**
 * Matches `Mail::send('view', $data)`. Sending a mailable renders nothing here.
 */
final class MailSendMatcher
{
    /**
     * Keys of an array of views, with or without names. `raw` holds content.
     */
    private const VIEW_KEYS = [0, 1, 'html', 'text'];

    public function __construct(
        private readonly ViewDataParametersAnalyzer $viewDataParametersAnalyzer,
        private readonly ViewNameResolver $viewNameResolver,
    ) {
    }

    /**
     * @return list<RenderTemplateWithParameters>
     */
    public function match(MethodCall|StaticCall $call, Scope $scope): array
    {
        if (! $call->name instanceof Identifier || $call->name->name !== 'send' || ! $this->isMailer($call, $scope)) {
            return [];
        }

        $supplied = [
            'message' => new ObjectType(Message::class),
            'mailer' => new StringType(),
        ];
        $resolvedParameters = (new ResolvedParameters($supplied))
            ->withFallback($this->viewDataParametersAnalyzer->resolveArgument($call, 1, 'data', $scope));

        $templates = [];
        foreach ($this->viewNames($call, $scope) as $viewName) {
            $templates[] = RenderTemplateWithParameters::fromResolved($viewName, $resolvedParameters, array_keys($supplied));
        }

        return $templates;
    }

    private function isMailer(MethodCall|StaticCall $call, Scope $scope): bool
    {
        if ($call instanceof StaticCall) {
            return CallArguments::isStaticCallOn($call, Mail::class, $scope);
        }

        return (new ObjectType(Mailer::class))->isSuperTypeOf($scope->getType($call->var))
            ->yes();
    }

    /**
     * @return list<string|null>
     */
    private function viewNames(MethodCall|StaticCall $call, Scope $scope): array
    {
        $viewNames = $this->viewNameResolver->resolveArgument($call, 0, 'view', $scope);
        $arg = CallArguments::find($call, 0, 'view');
        if ($viewNames !== [] || ! $arg instanceof Arg) {
            return $viewNames;
        }

        $type = $scope->getType($arg->value);
        $constantArrays = $type->getConstantArrays();
        if ($constantArrays === [] && $type->isArray()->yes()) {
            return [null];
        }

        foreach ($constantArrays as $constantArray) {
            $valueTypes = $constantArray->getValueTypes();
            foreach ($constantArray->getKeyTypes() as $index => $keyType) {
                if (in_array($keyType->getValue(), self::VIEW_KEYS, true)) {
                    $viewNames = [...$viewNames, ...$this->viewNameResolver->namesIn($valueTypes[$index])];
                }
            }
        }

        return array_values(array_unique($viewNames));
    }
}
