<?php

declare(strict_types=1);

namespace App\Core\Runtime;

use App\Core\Exception\FixtureException;
use App\Core\Exception\MultiFakerException;
use App\Core\Fixture\FixtureInstance;
use App\Core\Value\ArrayValue;
use App\Core\Value\Callback;
use App\Core\Value\Deferred;
use App\Core\Value\Expression;
use App\Core\Value\FixtureExpressionLanguage;
use App\Core\Value\FixtureView;
use App\Core\Value\Interpolation;
use App\Core\Value\Literal;
use App\Core\Value\Lookup;
use App\Core\Value\Reference;
use App\Core\Value\Value;
use Faker\Generator;
use Symfony\Component\Uid\Uuid;

/**
 * Turns a fixture into a record (field => value), resolving Faker calls, expressions and references.
 *
 * Faker is re-seeded for every fixture from the run seed and the fixture id, so a fixture gets the
 * same values whatever the other fixtures of the scenario are.
 */
final readonly class Evaluator
{
    private Uuid $uuidNamespace;

    public function __construct(
        private FixtureExpressionLanguage $expressionLanguage,
        private ReferenceStore $store,
        private Generator $faker,
        private int $seed,
        private ?\Closure $lookup = null,
    ) {
        $this->uuidNamespace = Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), 'multi-faker:'.$seed);
    }

    /**
     * @return array<string, mixed>
     */
    public function evaluate(FixtureInstance $instance): array
    {
        $this->faker->seed(crc32($this->seed.'|'.$instance->id()));
        $context = new FixtureContext($instance, $this->store, $this->faker, $this->uuidNamespace, $this->lookup);

        foreach ($instance->definition->fields as $field => $value) {
            try {
                $context->set($field, $this->resolve($value, $context));
            } catch (MultiFakerException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new FixtureException(\sprintf('%s (%s): cannot evaluate field "%s": %s', $instance->id(), $instance->definition->source, $field, $e->getMessage()), previous: $e);
            }
        }

        return $context->fields();
    }

    /**
     * Values of the "!deferred" fields, once every entity is written.
     *
     * @return array<string, mixed>
     */
    public function evaluateDeferred(FixtureInstance $instance): array
    {
        $this->faker->seed(crc32($this->seed.'|'.$instance->id().'|deferred'));
        $context = new FixtureContext($instance, $this->store, $this->faker, $this->uuidNamespace, $this->lookup);

        $values = [];
        foreach ($instance->definition->deferredFields() as $field => $deferred) {
            try {
                $values[$field] = $this->resolve($deferred->value, $context);
            } catch (MultiFakerException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new FixtureException(\sprintf('%s (%s): cannot evaluate deferred field "%s": %s', $instance->id(), $instance->definition->source, $field, $e->getMessage()), previous: $e);
            }
        }

        return $values;
    }

    private function resolve(Value $value, FixtureContext $context): mixed
    {
        return match (true) {
            $value instanceof Literal => \is_string($value->value) && null !== $context->current()
                ? str_replace('{current}', (string) $context->current(), $value->value)
                : $value->value,
            $value instanceof Reference => $this->reference($value, $context),
            $value instanceof Lookup => $this->path($context->lookup($value->entity, $value->criteria), $value->path, $value->source),
            $value instanceof Deferred => null,
            $value instanceof Expression => $this->unwrap($this->expressionLanguage->evaluate($value->parsed, [
                'faker' => $this->faker,
                'self' => $context->self(),
                FixtureExpressionLanguage::CONTEXT => $context,
            ])),
            $value instanceof Interpolation => implode('', array_map(
                fn (string|Expression $part): string => \is_string($part) ? $part : $this->stringify($this->resolve($part, $context)),
                $value->parts,
            )),
            $value instanceof ArrayValue => array_map(fn (Value $item): mixed => $this->resolve($item, $context), $value->items),
            $value instanceof Callback => $this->unwrap(($value->closure)($context)),
            default => throw new \LogicException(\sprintf('Unsupported value %s.', $value::class)),
        };
    }

    private function reference(Reference $reference, FixtureContext $context): mixed
    {
        return $this->path($context->ref($reference->entity, $reference->key), $reference->path, $reference->source);
    }

    /**
     * @param list<string> $path
     */
    private function path(FixtureView $view, array $path, string $source): mixed
    {
        if ([] === $path) {
            return $view->id();
        }

        $result = $view;
        foreach ($path as $segment) {
            if (!$result instanceof FixtureView) {
                throw new FixtureException(\sprintf('"%s": "%s" is not an object.', $source, $segment));
            }
            $result = $result->get($segment);
        }

        return $result instanceof FixtureView ? ($result->id() ?? $result->toArray()) : $result;
    }

    private function unwrap(mixed $value): mixed
    {
        if ($value instanceof FixtureView) {
            return $value->id() ?? $value->toArray();
        }

        return $value;
    }

    private function stringify(mixed $value): string
    {
        return match (true) {
            null === $value => '',
            \is_bool($value) => $value ? 'true' : 'false',
            \is_scalar($value), $value instanceof \Stringable => (string) $value,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            default => json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
        };
    }
}
