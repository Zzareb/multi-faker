<?php

declare(strict_types=1);

namespace App\Tests\Unit\Fixture;

use App\Core\Exception\FixtureException;
use App\Core\Fixture\FixtureBuilder;
use App\Core\Fixture\FixtureLoadContext;
use App\Core\Fixture\FixtureLoader;
use App\Core\Fixture\FixtureSet;
use App\Core\Value\Deferred;
use App\Core\Value\Dependency;
use App\Core\Value\FixtureExpressionLanguage;
use App\Core\Value\Literal;
use App\Core\Value\ValueCompiler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * Scenario parameters (%name%) and fixture templates ("(template)", "(extends a, b)").
 */
final class FixtureLoadContextTest extends TestCase
{
    public function testParametersAreSubstitutedInKeysAndValues(): void
    {
        $fixtures = $this->load([
            'crm.customer' => [
                'customer_{1..%count%}' => ['segment' => '%segment%', 'limit' => '%limit%', 'label' => '%segment% at 100%%'],
            ],
        ], ['count' => 3, 'segment' => 'vip', 'limit' => 500]);

        self::assertSame(3, $fixtures->count('crm.customer'));
        $fields = $fixtures->definitions('crm.customer')[0]->fields;
        self::assertEquals(new Literal('vip'), $fields['segment']);
        self::assertEquals(new Literal(500), $fields['limit'], 'a whole value keeps its type');
        self::assertEquals(new Literal('vip at 100%'), $fields['label']);
    }

    public function testParametersAreSubstitutedInDeferredValues(): void
    {
        $fixtures = $this->load(['crm.employee' => ['e' => ['manager_id' => new TaggedValue('deferred', '@crm.employee.%boss%')]]], ['boss' => 'alice']);

        $value = $fixtures->definitions('crm.employee')[0]->fields['manager_id'];
        self::assertInstanceOf(Deferred::class, $value);
        self::assertEquals([new Dependency('crm.employee', 'alice', null)], $value->deferredDependencies());
    }

    public function testUnknownParameter(): void
    {
        $this->expectException(FixtureException::class);
        $this->expectExceptionMessageIsOrContains('unknown parameter "%missing%"');

        $this->load(['crm.customer' => ['c' => ['x' => '%missing%']]]);
    }

    public function testTemplatesAreInheritedAndNotLoaded(): void
    {
        $fixtures = $this->load([
            'crm.customer' => [
                'base (template)' => ['country' => 'FR', 'segment' => 'standard', 'active' => true],
                'vip (template, extends base)' => ['segment' => 'vip'],
                'alice (extends vip)' => ['email' => 'alice@x.test'],
                'bob (extends base)' => ['active' => false],
            ],
        ]);

        self::assertSame(2, $fixtures->count('crm.customer'));
        [$alice, $bob] = $fixtures->definitions('crm.customer');
        self::assertSame('alice', $alice->keys->pattern);
        self::assertEquals(
            ['country' => new Literal('FR'), 'segment' => new Literal('vip'), 'active' => new Literal(true), 'email' => new Literal('alice@x.test')],
            $alice->fields,
        );
        self::assertEquals(new Literal(false), $bob->fields['active']);
    }

    public function testTemplatesAreSharedBetweenFiles(): void
    {
        $compiler = new ValueCompiler(new FixtureExpressionLanguage());
        $context = new FixtureLoadContext();
        $loader = new FixtureLoader($compiler);
        $loader->loadArray(['crm.customer' => ['base (template)' => ['country' => 'FR']]], 'a.yaml', $context);

        $fixtures = $loader->loadArray(['crm.customer' => ['alice (extends base)' => ['email' => 'a@x.test']]], 'b.yaml', $context);

        self::assertEquals(new Literal('FR'), $fixtures->definitions('crm.customer')[0]->fields['country']);
    }

    public function testUnknownTemplate(): void
    {
        $this->expectException(FixtureException::class);
        $this->expectExceptionMessageIsOrContains('unknown template "nope"');

        $this->load(['crm.customer' => ['alice (extends nope)' => ['email' => 'a@x.test']]]);
    }

    public function testPhpBuilderSupportsTemplatesAndParameters(): void
    {
        $context = new FixtureLoadContext(['count' => 2]);
        $builder = new FixtureBuilder(new ValueCompiler(new FixtureExpressionLanguage()), 'test.php', $context);
        $builder->entity('crm.customer')
            ->template('base', ['country' => 'FR'])
            ->add('customer_{1..%count%}', ['email' => 'c{current}@x.test'], extends: ['base']);

        $fixtures = $builder->fixtures();

        self::assertSame(2, $fixtures->count('crm.customer'));
        self::assertSame(2, $builder->param('count'));
        self::assertEquals(new Literal('FR'), $fixtures->definitions('crm.customer')[0]->fields['country']);
    }

    /**
     * @param array<string, mixed> $content
     * @param array<string, mixed> $parameters
     */
    private function load(array $content, array $parameters = []): FixtureSet
    {
        return new FixtureLoader(new ValueCompiler(new FixtureExpressionLanguage()))->loadArray($content, 'test.yaml', new FixtureLoadContext($parameters));
    }
}
