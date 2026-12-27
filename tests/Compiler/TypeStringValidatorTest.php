<?php

declare(strict_types=1);

namespace Bladestan\Tests\Compiler;

use App\Enums\Partial;
use Bladestan\Compiler\TypeStringValidator;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\Type;
use PHPUnit\Framework\Attributes\DataProvider;

final class TypeStringValidatorTest extends PHPStanTestCase
{
    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../config/extension.neon'];
    }

    #[DataProvider('typeProvider')]
    public function testQualifiesOnlyClassNames(string $typeString, string $expected): void
    {
        $typeStringValidator = self::getContainer()->getByType(TypeStringValidator::class);
        $type = $typeStringValidator->resolve($typeString);
        self::assertInstanceOf(Type::class, $type);

        $qualified = $typeStringValidator->qualifyClassNames($typeString, $type);

        self::assertSame($expected, $qualified);
        self::assertTrue($typeStringValidator->resolve($qualified)?->equals($type));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function typeProvider(): iterable
    {
        yield 'no class' => ['non-empty-string|null', 'non-empty-string|null'];
        yield 'nullable class' => ['App\Models\User|null', '\App\Models\User|null'];
        yield 'global class' => ['stdClass', '\stdClass'];
        yield 'nested in generics' => [
            'Illuminate\Support\Collection<int, App\Models\User|int>',
            '\Illuminate\Support\Collection<int, \App\Models\User|int>',
        ];
        yield 'class-string' => ['class-string<App\Models\User>', 'class-string<\App\Models\User>'];
        yield 'closure' => ['Closure(App\Models\User): stdClass', '\Closure(\App\Models\User): \stdClass'];
        yield 'shape keys' => [
            'array{stdClass: stdClass, Closure?: Closure}',
            'array{stdClass: \stdClass, Closure?: \Closure}',
        ];
        yield 'enum case' => [Partial::class . '::First', '\\' . Partial::class . '::First'];
        yield 'literal string' => ["'stdClass'|stdClass", "'stdClass'|\stdClass"];
    }
}
