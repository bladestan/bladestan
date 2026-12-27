<?php

declare(strict_types=1);

namespace Bladestan\NodeAnalyzer;

use Bladestan\ValueObject\RenderTemplateWithParameters;
use Bladestan\ValueObject\ResolvedParameters;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\View\Factory as ViewFactoryContract;
use Illuminate\Http\Response;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Message;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\View;
use Illuminate\View\Component;
use Illuminate\View\Factory as ViewFactory;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\UnionType;

final class BladeViewMethodsMatcher
{
    /**
     * @var string
     */
    private const VIEW = 'view';

    /**
     * @var string
     */
    private const MAKE = 'make';

    /**
     * @var string
     */
    private const FIRST = 'first';

    /**
     * @var string
     */
    private const EACH = 'renderEach';

    /**
     * @var string
     */
    private const WHEN = 'renderWhen';

    /**
     * @var string
     */
    private const UNLESS = 'renderUnless';

    /**
     * @var string
     */
    private const MARKDOWN = 'markdown';

    /**
     * @var string
     */
    private const TEXT = 'text';

    /**
     * @var list<string>
     */
    private const VIEW_FACTORY_METHOD_NAMES = [self::MAKE, self::WHEN, self::UNLESS, self::FIRST, self::EACH];

    private const MAIL_METHOD_NAMES = [self::VIEW, self::MARKDOWN, self::TEXT];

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
    public function match(MethodCall|StaticCall $call, Scope $scope): array
    {
        if (! $call->name instanceof Identifier) {
            return [];
        }

        $methodName = $call->name->name;
        if ($call instanceof MethodCall) {
            $calledOnType = $scope->getType($call->var);
        } elseif ($methodName !== self::MAKE && CallArguments::isStaticCallOn($call, View::class, $scope)) {
            // LaravelViewFunctionMatcher handles View::make() like view().
            $calledOnType = new ObjectType(ViewFactory::class);
        } else {
            return [];
        }

        if (! $this->isCalledOnTypeABladeView($calledOnType, $methodName)) {
            return [];
        }

        if ($methodName === self::EACH) {
            return $this->matchEach($call, $scope);
        }

        $viewNames = $this->resolveViewNames($methodName, $call, $scope);
        if ($viewNames === []) {
            return [];
        }

        // A `with*` method called on a response is not about the view.
        $data = $this->isClassWithViewMethod($calledOnType)
            ? new ResolvedParameters([])
            : $this->magicViewWithCallParameterResolver->resolve($call, $scope);

        $suppliedVariables = [];
        if ($this->isClassWithMessage($calledOnType)) {
            $suppliedVariables[] = 'message';
            $data = $data->withFallback(new ResolvedParameters([
                'message' => new ObjectType(Message::class),
            ]));
        }

        $dataPosition = in_array($methodName, [self::WHEN, self::UNLESS], true) ? 2 : 1;
        $isFactory = in_array($methodName, self::VIEW_FACTORY_METHOD_NAMES, true);
        $data = $data->withFallback(
            $isFactory
                ? $this->viewDataParametersAnalyzer->resolveFactoryData($call, $dataPosition, $scope)
                : $this->viewDataParametersAnalyzer->resolveArgument($call, $dataPosition, 'data', $scope),
        );
        $forwardsScope = $isFactory && $this->viewDataParametersAnalyzer->forwardsScope($call, $dataPosition);

        $nativeReflection = $calledOnType->getObjectClassReflections()[0];
        $classData = $nativeReflection->is(Component::class)
            ? $this->classPropertiesResolver->resolveForComponentView($call, $nativeReflection, $scope)
            : new ResolvedParameters($this->classPropertiesResolver->resolve($nativeReflection, $scope));
        if ($nativeReflection->is(MailMessage::class)) {
            // The message's own contents (its subject, lines and action), which
            // Laravel hands to the view alongside the caller's data.
            $suppliedVariables = [
                ...$suppliedVariables,
                ...array_keys(array_diff_key($classData->parameters, $data->parameters)),
            ];
        }

        $data = $data->withFallback($classData);

        $templates = [];
        foreach ($viewNames as $viewName) {
            $templates[] = RenderTemplateWithParameters::fromResolved($viewName, $data, $suppliedVariables, $forwardsScope);
        }

        return $templates;
    }

    /**
     * @return list<string|null>
     */
    private function resolveViewNames(string $methodName, MethodCall|StaticCall $call, Scope $scope): array
    {
        return match ($methodName) {
            self::FIRST => $this->viewNameResolver->resolveFirst($call, 0, 'views', $scope),
            self::WHEN, self::UNLESS => $this->viewNameResolver->resolveArgument($call, 1, 'view', $scope),
            self::TEXT => $this->viewNameResolver->resolveArgument($call, 0, 'textView', $scope),
            default => $this->viewNameResolver->resolveArgument($call, 0, 'view', $scope),
        };
    }

    private function isClassWithViewMethod(Type $objectType): bool
    {
        return (new UnionType([
            new ObjectType(ResponseFactory::class),
            new ObjectType(Response::class),
            new ObjectType(Component::class),
        ]))->isSuperTypeOf($objectType)
            ->yes();
    }

    private function isClassWithMessage(Type $objectType): bool
    {
        return (new UnionType([
            new ObjectType(Mailable::class),
            new ObjectType(MailMessage::class),
        ]))->isSuperTypeOf($objectType)
            ->yes();
    }

    private function isCalledOnTypeABladeView(Type $objectType, string $methodName): bool
    {
        // view() is typed as the contract, which lacks most of the methods.
        if ((new ObjectType(ViewFactoryContract::class))->isSuperTypeOf($objectType)->yes()) {
            return in_array($methodName, self::VIEW_FACTORY_METHOD_NAMES, true);
        }

        if ($this->isClassWithMessage($objectType)) {
            return in_array($methodName, self::MAIL_METHOD_NAMES, true);
        }

        if ($this->isClassWithViewMethod($objectType)) {
            return $methodName === self::VIEW;
        }

        return false;
    }

    /**
     * @return list<RenderTemplateWithParameters>
     */
    private function matchEach(MethodCall|StaticCall $call, Scope $scope): array
    {
        $templates = [];

        $resolvedParameters = $this->resolveEachVariables($call, $scope);
        foreach ($this->viewNameResolver->resolveArgument($call, 0, 'view', $scope) as $viewName) {
            $templates[] = RenderTemplateWithParameters::fromResolved($viewName, $resolvedParameters);
        }

        // Rendered without data when there are no items.
        foreach ($this->viewNameResolver->resolve(CallArguments::find($call, 3, 'empty'), $scope) as $viewName) {
            if ($viewName === null || ! str_starts_with($viewName, 'raw|')) {
                $templates[] = RenderTemplateWithParameters::fromResolved($viewName, new ResolvedParameters([]));
            }
        }

        return $templates;
    }

    private function resolveEachVariables(MethodCall|StaticCall $call, Scope $scope): ResolvedParameters
    {
        $keyType = new MixedType();
        $itemType = new MixedType();

        $items = CallArguments::find($call, 1, 'data');
        if ($items instanceof Arg) {
            $type = $scope->getType($items->value);
            $arrays = $type->getConstantArrays() ?: $type->getArrays();
            if (count($arrays) === 1) {
                $keyType = $arrays[0]->getKeyType();
                $itemType = $arrays[0]->getItemType();
            }
        }

        $itemNames = [];
        $iterator = CallArguments::find($call, 2, 'iterator');
        if ($iterator instanceof Arg) {
            foreach ($scope->getType($iterator->value)->getConstantStrings() as $constantStringType) {
                $itemNames[] = $constantStringType->getValue();
            }
        }

        return ResolvedParameters::oneOf($itemNames, $itemType)
            ->withFallback(new ResolvedParameters([
                'key' => $keyType,
            ]));
    }
}
