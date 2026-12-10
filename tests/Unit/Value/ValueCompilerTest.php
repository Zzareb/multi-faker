<?php

declare(strict_types=1);

namespace App\Tests\Unit\Value;

use App\Core\Exception\FixtureException;
use App\Core\Value\ArrayValue;
use App\Core\Value\Deferred;
use App\Core\Value\Dependency;
use App\Core\Value\Expression;
use App\Core\Value\FixtureExpressionLanguage;
use App\Core\Value\Interpolation;
use App\Core\Value\Literal;
use App\Core\Value\Lookup;
use App\Core\Value\Reference;
use App\Core\Value\ValueCompiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Tag\TaggedValue;

final class ValueCompilerTest extends TestCase
{
    private ValueCompiler $compiler;

    protected function setUp(): void
    {
        $this->compiler = new ValueCompiler(new FixtureExpressionLanguage());
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function literals(): iterable
    {
        yield 'string' => ['hello', 'hello'];
        yield 'int' => [42, 42];
        yield 'null' => [null, null];
        yield 'bool' => [true, true];
        yield 'escaped at' => ['\@not-a-ref', '@not-a-ref'];
        yield 'escaped equal' => ['\=1+1', '=1+1'];
        yield 'escaped bracket' => ['a \<b> c', 'a <b> c'];
        yield 'comparison is not an expression' => ['1 < 2', '1 < 2'];
        yield 'email is not a reference' => ['john@example.com', 'john@example.com'];
        yield 'current placeholder kept' => ['user{current}', 'user{current}'];
    }

    #[DataProvider('literals')]
    public function testLiterals(mixed $raw, mixed $expected): void
    {
        $value = $this->compiler->compile($raw, 'test');

        self::assertInstanceOf(Literal::class, $value);
        self::assertSame($expected, $value->value);
    }

    public function testReferenceToIdentifier(): void
    {
        $value = $this->compiler->compile('@crm.customer.alice', 'test');

        self::assertInstanceOf(Reference::class, $value);
        self::assertSame('crm.customer', $value->entity);
        self::assertSame('alice', $value->key);
        self::assertSame([], $value->path);
        self::assertEquals([new Dependency('crm.customer', 'alice', null)], $value->dependencies());
    }

    public function testReferenceToNestedField(): void
    {
        $value = $this->compiler->compile('@crm.customer.customer_{current}.address.city', 'test');

        self::assertInstanceOf(Reference::class, $value);
        self::assertSame('customer_{current}', $value->key);
        self::assertSame(['address', 'city'], $value->path);
        self::assertSame('address', $value->dependencies()[0]->field);
    }

    public function testWildcardReference(): void
    {
        $value = $this->compiler->compile('@crm.customer.*', 'test');

        self::assertInstanceOf(Reference::class, $value);
        self::assertTrue($value->dependencies()[0]->isWildcard());
    }

    public function testLookupOfExistingData(): void
    {
        $value = $this->compiler->compile('@crm.customer[email = ops@acme.test, region=\'EU\'].address.city', 'test');

        self::assertInstanceOf(Lookup::class, $value);
        self::assertSame('crm.customer', $value->entity);
        self::assertSame(['email' => 'ops@acme.test', 'region' => 'EU'], $value->criteria);
        self::assertSame(['address', 'city'], $value->path);
        self::assertEquals([new Dependency('crm.customer', null, Dependency::ALL_FIELDS, external: true)], $value->dependencies());
    }

    public function testDeferredTag(): void
    {
        $value = $this->compiler->compile(new TaggedValue('deferred', '@crm.employee.*'), 'test');

        self::assertInstanceOf(Deferred::class, $value);
        self::assertSame([], $value->dependencies(), 'no ordering constraint');
        self::assertEquals([new Dependency('crm.employee', '*', null)], $value->deferredDependencies());
    }

    public function testDeferredOnlyOnATopLevelField(): void
    {
        $this->expectException(FixtureException::class);
        $this->expectExceptionMessageIsOrContains('c.meta.manager: !deferred is only allowed on a field of the fixture, not inside a map or a list.');

        $this->compiler->compile(['manager' => new TaggedValue('deferred', '@crm.employee.*')], 'c.meta');
    }

    public function testUnknownTag(): void
    {
        $this->expectException(FixtureException::class);
        $this->expectExceptionMessageIsOrContains('unknown tag "!later"');

        $this->compiler->compile(new TaggedValue('later', 'x'), 'test');
    }

    public function testLookupInExpressionsNeedsALiteralEntity(): void
    {
        $this->expectException(FixtureException::class);
        $this->expectExceptionMessageIsOrContains('first argument of lookup() must be a literal entity id');

        $this->compiler->compile("=lookup(self.entity, {email: 'x'})", 'test');
    }

    public function testInvalidReference(): void
    {
        $this->expectException(FixtureException::class);
        $this->expectExceptionMessageIsOrContains('invalid reference "@nope"');

        $this->compiler->compile('@nope', 'test');
    }

    public function testFakerShorthandIsAnExpression(): void
    {
        $value = $this->compiler->compile('<numberBetween(1, 10)>', 'test');

        self::assertInstanceOf(Expression::class, $value);
        self::assertSame('faker.numberBetween(1, 10)', $value->source);
    }

    public function testBuiltinFunctionsAreNotFakerCalls(): void
    {
        $value = $this->compiler->compile('<current()>', 'test');

        self::assertInstanceOf(Expression::class, $value);
        self::assertSame('current()', $value->source);
    }

    public function testInterpolation(): void
    {
        $value = $this->compiler->compile('Dear <firstName()> <lastName()>!', 'test');

        self::assertInstanceOf(Interpolation::class, $value);
        self::assertCount(5, $value->parts);
        self::assertSame('Dear ', $value->parts[0]);
        self::assertSame('!', $value->parts[4]);
    }

    public function testInterpolationWithBracketsInArguments(): void
    {
        $value = $this->compiler->compile('<randomElement(["a>b", "c"])>', 'test');

        self::assertInstanceOf(Expression::class, $value);
        self::assertSame('faker.randomElement(["a>b", "c"])', $value->source);
    }

    public function testExpressionDependencies(): void
    {
        $value = $this->compiler->compile('=ref("crm.customer", "alice").email ~ ref("billing.account", "a_" ~ current()).number', 'test');

        self::assertInstanceOf(Expression::class, $value);
        self::assertEquals([
            new Dependency('crm.customer', 'alice', Dependency::ALL_FIELDS),
            new Dependency('billing.account', null, Dependency::ALL_FIELDS),
        ], $value->dependencies());
    }

    public function testRefNeedsLiteralEntity(): void
    {
        $this->expectException(FixtureException::class);
        $this->expectExceptionMessageIsOrContains('first argument of ref() must be a literal');

        $this->compiler->compile('=ref("crm." ~ "customer", "alice")', 'test');
    }

    public function testInvalidExpression(): void
    {
        $this->expectException(FixtureException::class);

        $this->compiler->compile('=1 +', 'test');
    }

    public function testArraysAreCompiledRecursively(): void
    {
        $value = $this->compiler->compile(['owner' => '@crm.customer.alice', 'tags' => ['a', '<word()>']], 'test');

        self::assertInstanceOf(ArrayValue::class, $value);
        self::assertCount(1, $value->dependencies());
        self::assertInstanceOf(ArrayValue::class, $value->items['tags']);
        self::assertInstanceOf(Expression::class, $value->items['tags']->items[1]);
    }
}
