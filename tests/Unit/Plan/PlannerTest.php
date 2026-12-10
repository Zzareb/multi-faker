<?php

declare(strict_types=1);

namespace App\Tests\Unit\Plan;

use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use App\Core\Exception\FixtureException;
use App\Core\Exception\PlanException;
use App\Core\Fixture\FixtureLoader;
use App\Core\Fixture\FixtureSet;
use App\Core\Plan\LoadPlan;
use App\Core\Plan\Planner;
use App\Core\Value\FixtureExpressionLanguage;
use App\Core\Value\ValueCompiler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Tag\TaggedValue;

final class PlannerTest extends TestCase
{
    public function testEntitiesAreOrderedByDependencyThenDeclaration(): void
    {
        $plan = $this->plan([
            'billing.account' => ['a' => ['customer_id' => '@crm.customer.alice']],
            'crm.note' => ['n' => ['text' => 'hello']],
            'crm.customer' => ['alice' => ['email' => 'a@x.test', 'segment' => '@crm.segment.vip']],
            'crm.segment' => ['vip' => ['code' => 'VIP']],
        ]);

        self::assertSame(['crm.note', 'crm.segment', 'crm.customer', 'billing.account'], $plan->order());
    }

    public function testCycleIsReportedWithItsPath(): void
    {
        $this->expectException(PlanException::class);
        $this->expectExceptionMessageIsOrContains('crm.a -> crm.b -> crm.a');

        $this->plan([
            'crm.a' => ['x' => ['b' => '@crm.b.y']],
            'crm.b' => ['y' => ['a' => '@crm.a.x']],
        ]);
    }

    public function testUnknownFixtureKey(): void
    {
        $this->expectException(PlanException::class);
        $this->expectExceptionMessageIsOrContains('unknown fixture "crm.customer.customer_4"');

        $this->plan([
            'crm.customer' => ['customer_{1..3}' => ['email' => 'c{current}@x.test']],
            'billing.account' => ['account_{1..4}' => ['customer_id' => '@crm.customer.customer_{current}']],
        ]);
    }

    public function testDuplicateKeysAreFoundWithoutReferences(): void
    {
        $this->expectException(FixtureException::class);
        $this->expectExceptionMessageIsOrContains('Fixture "crm.customer.customer_3" is defined twice');

        $this->plan(['crm.customer' => [
            'customer_{1..3}' => ['email' => 'c{current}@x.test'],
            'customer_{3..4}' => ['email' => 'd{current}@x.test'],
        ]]);
    }

    public function testDeferredReferencesBreakCyclesAndAllowRandomSelfReferences(): void
    {
        $plan = $this->plan([
            'crm.a' => ['x' => ['b' => new TaggedValue('deferred', '@crm.b.y')]],
            'crm.b' => ['y' => ['a' => '@crm.a.x']],
            'crm.employee' => ['e_{1..3}' => ['manager' => new TaggedValue('deferred', '@crm.employee.*')]],
        ]);

        self::assertSame(['crm.a', 'crm.b', 'crm.employee'], $plan->order());
        self::assertSame(['b'], $plan->entities[0]->deferredFields);
        self::assertFalse($plan->entities[2]->selfReferencing, 'deferred self references need no waves');
        self::assertNull($plan->entities[0]->retainedFields, 'every field is kept to locate rows for the update');
    }

    public function testLookupsOfExistingDataNeedNoFixture(): void
    {
        $plan = $this->plan([
            'billing.account' => ['a' => ['customer_id' => '@crm.customer[email=ops@acme.test]']],
        ]);

        self::assertSame(['billing.account'], $plan->order());
        self::assertSame(['crm.customer'], array_keys($plan->lookups));
        self::assertContains('crm.db', $plan->connections());
    }

    public function testLookupsRunAfterTheEntityWhenTheScenarioAlsoLoadsIt(): void
    {
        $plan = $this->plan([
            'billing.account' => ['a' => ['customer_id' => "=lookup('crm.customer', {email: 'a@x.test'}).id()"]],
            'crm.customer' => ['alice' => ['email' => 'a@x.test']],
        ]);

        self::assertSame(['crm.customer', 'billing.account'], $plan->order());
    }

    public function testEntityWithoutFixtures(): void
    {
        $this->expectException(PlanException::class);
        $this->expectExceptionMessageIsOrContains('has no fixture of that entity');

        $this->plan(['billing.account' => ['a' => ['customer_id' => '@crm.customer.*']]]);
    }

    public function testSelfReferenceIsAllowedWithExplicitKeys(): void
    {
        $plan = $this->plan([
            'crm.category' => [
                'child' => ['parent_id' => '@crm.category.root'],
                'root' => ['parent_id' => null],
            ],
        ]);

        self::assertTrue($plan->entities[0]->selfReferencing);
    }

    public function testRandomSelfReferenceIsRefused(): void
    {
        $this->expectException(PlanException::class);

        $this->plan(['crm.category' => ['c_{1..3}' => ['parent_id' => '@crm.category.*']]]);
    }

    public function testOnlyReferencedFieldsAreRetained(): void
    {
        $plan = $this->plan([
            'crm.customer' => ['alice' => ['email' => 'a@x.test', 'company' => 'ACME', 'notes' => 'long text']],
            'billing.account' => ['a' => ['customer_id' => '@crm.customer.alice', 'email' => '@crm.customer.alice.email']],
        ]);

        self::assertSame(['id', 'email'], $plan->entities[0]->retainedFields);
        self::assertSame(['id'], $plan->entities[1]->retainedFields);
    }

    public function testExpressionsRetainEveryField(): void
    {
        $plan = $this->plan([
            'crm.customer' => ['alice' => ['email' => 'a@x.test']],
            'billing.account' => ['a' => ['label' => 'Account of <ref("crm.customer", "alice").email>']],
        ]);

        self::assertNull($plan->entities[0]->retainedFields);
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $fixtures
     */
    private function plan(array $fixtures): LoadPlan
    {
        return new Planner()->plan(self::fixtures($fixtures), self::mapping(...));
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $fixtures
     */
    public static function fixtures(array $fixtures): FixtureSet
    {
        return new FixtureLoader(new ValueCompiler(new FixtureExpressionLanguage()))->loadArray($fixtures, 'test.yaml');
    }

    public static function mapping(string $entity): EntityMapping
    {
        [$app, $name] = explode('.', $entity);

        return new EntityMapping($app, $name, 'id', [], null, [new StepMapping($app.'.db', null, ['table' => $name])]);
    }
}
