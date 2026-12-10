<?php

declare(strict_types=1);

namespace App\Tests\Unit\Runtime;

use App\Core\Exception\FixtureException;
use App\Core\Fixture\FixtureInstance;
use App\Core\Fixture\FixtureSet;
use App\Core\Runtime\Evaluator;
use App\Core\Runtime\InMemoryReferenceStore;
use App\Core\Value\FixtureExpressionLanguage;
use App\Tests\Unit\Plan\PlannerTest;
use Faker\Factory;
use PHPUnit\Framework\TestCase;

final class EvaluatorTest extends TestCase
{
    private InMemoryReferenceStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemoryReferenceStore();
        $this->store->retain('crm.customer', 'id', null);
        $this->store->put('crm.customer', 'alice', ['id' => 7, 'email' => 'alice@x.test', 'address' => ['city' => 'Lyon']]);
        $this->store->put('crm.customer', 'customer_2', ['id' => 8, 'email' => 'c2@x.test', 'address' => ['city' => 'Paris']]);
    }

    public function testReferencesAndCurrent(): void
    {
        $record = $this->evaluate([
            'billing.account' => ['account_{1..2}' => [
                'number' => 'ACC-{current}',
                'customer_id' => '@crm.customer.alice',
                'email' => '@crm.customer.alice.email',
                'city' => '@crm.customer.alice.address.city',
                'index' => '<current()>',
                'label' => 'Account <current()> of <ref("crm.customer", "alice").email>',
                'mirror' => '=self.number ~ "/" ~ self.customer_id',
                'whole' => '=ref("crm.customer", "alice")',
            ]],
        ], 'billing.account', 1);

        self::assertSame([
            'number' => 'ACC-2',
            'customer_id' => 7,
            'email' => 'alice@x.test',
            'city' => 'Lyon',
            'index' => 2,
            'label' => 'Account 2 of alice@x.test',
            'mirror' => 'ACC-2/7',
            'whole' => 7,
        ], $record);
    }

    public function testCurrentInReferenceKey(): void
    {
        $record = $this->evaluate(['billing.account' => ['a_{2..2}' => ['customer_id' => '@crm.customer.customer_{current}']]], 'billing.account');

        self::assertSame(8, $record['customer_id']);
    }

    public function testSameSeedSameValuesWhateverTheOrder(): void
    {
        $fixtures = ['crm.customer' => ['c_{1..3}' => ['email' => '<safeEmail()>', 'id' => '<uuid()>', 'pick' => '@crm.customer.*']]];

        $first = $this->evaluate($fixtures, 'crm.customer', 2, seed: 42);
        $again = $this->evaluate($fixtures, 'crm.customer', 2, seed: 42);
        $otherSeed = $this->evaluate($fixtures, 'crm.customer', 2, seed: 43);

        self::assertSame($first, $again);
        self::assertNotSame($first['email'], $otherSeed['email']);
        self::assertIsString($first['id']);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $first['id']);
    }

    public function testFakerKeepsTypes(): void
    {
        $record = $this->evaluate(['crm.customer' => ['x' => ['n' => '<numberBetween(5, 5)>', 'd' => '<dateTimeBetween("-1 year")>']]], 'crm.customer');

        self::assertSame(5, $record['n']);
        self::assertInstanceOf(\DateTimeInterface::class, $record['d']);
    }

    public function testUnknownFieldGivesAHelpfulError(): void
    {
        $this->expectException(FixtureException::class);
        $this->expectExceptionMessageIsOrContains('has no field "phone"');

        $this->evaluate(['billing.account' => ['a' => ['phone' => '@crm.customer.alice.phone']]], 'billing.account');
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $fixtures
     *
     * @return array<string, mixed>
     */
    private function evaluate(array $fixtures, string $entity, int $index = 0, int $seed = 1): array
    {
        $set = PlannerTest::fixtures($fixtures);
        $evaluator = new Evaluator(new FixtureExpressionLanguage(), $this->store, Factory::create(), $seed);

        return $evaluator->evaluate($this->instance($set, $entity, $index));
    }

    private function instance(FixtureSet $set, string $entity, int $index): FixtureInstance
    {
        $instances = iterator_to_array($set->instances($entity), false);

        return $instances[$index];
    }
}
