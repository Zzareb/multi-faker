<?php

declare(strict_types=1);

namespace App\Core\Runtime;

use App\Core\Exception\FixtureException;
use App\Core\Fixture\FixtureInstance;
use App\Core\Value\ExpressionContext;
use App\Core\Value\FixtureView;
use Faker\Generator;
use Symfony\Component\Uid\Uuid;

/**
 * ExpressionContext of the fixture being evaluated.
 */
final class FixtureContext implements ExpressionContext
{
    /** @var array<string, mixed> */
    private array $fields = [];

    private int $uuidCount = 0;

    public function __construct(
        private readonly FixtureInstance $instance,
        private readonly ReferenceStore $store,
        private readonly Generator $faker,
        private readonly Uuid $uuidNamespace,
        private readonly ?\Closure $lookup = null,
    ) {
    }

    /**
     * @param array<string, mixed> $criteria criteria values; "{current}" is replaced in strings
     */
    public function lookup(string $entity, array $criteria): FixtureView
    {
        if (!$this->lookup instanceof \Closure) {
            throw new FixtureException(\sprintf('%s: lookups of existing data are not available here.', $this->instance->id()));
        }

        $criteria = array_map(fn (mixed $v): mixed => \is_string($v) ? str_replace('{current}', (string) $this->instance->current, $v) : $v, $criteria);
        $view = ($this->lookup)($entity, $criteria);
        if (!$view instanceof FixtureView) {
            throw new \LogicException('The lookup resolver must return a FixtureView.');
        }

        return $view;
    }

    public function faker(): Generator
    {
        return $this->faker;
    }

    public function current(): int|string|null
    {
        return $this->instance->current;
    }

    public function ref(string $entity, string $key): FixtureView
    {
        $key = $this->resolveKey($entity, $key);
        $record = $this->store->get($entity, $key)
            ?? throw new FixtureException(\sprintf('%s: fixture "%s.%s" is unknown or not written yet.', $this->instance->id(), $entity, $key));

        return new FixtureView($entity.'.'.$key, $record, $this->store->identifier($entity));
    }

    public function self(): FixtureView
    {
        return new FixtureView($this->instance->id(), $this->fields);
    }

    public function uuid(): string
    {
        return Uuid::v5($this->uuidNamespace, $this->instance->id().'#'.$this->uuidCount++)->toRfc4122();
    }

    public function set(string $field, mixed $value): void
    {
        $this->fields[$field] = $value;
    }

    /**
     * @return array<string, mixed>
     */
    public function fields(): array
    {
        return $this->fields;
    }

    /**
     * Applies "{current}" and picks a random key for "*" patterns.
     */
    public function resolveKey(string $entity, string $key): string
    {
        $key = str_replace('{current}', (string) $this->instance->current, $key);
        if (!str_contains($key, '*')) {
            return $key;
        }

        $candidates = $this->store->keys($entity, $key);
        if ([] === $candidates) {
            throw new FixtureException(\sprintf('%s: no written "%s" fixture matches "%s".', $this->instance->id(), $entity, $key));
        }

        return $candidates[$this->faker->numberBetween(0, \count($candidates) - 1)];
    }
}
