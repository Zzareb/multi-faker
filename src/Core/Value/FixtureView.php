<?php

declare(strict_types=1);

namespace App\Core\Value;

use App\Core\Exception\FixtureException;

/**
 * Read-only access to fixture fields, usable as "view.field" and "view['field']" in expressions.
 *
 * @implements \ArrayAccess<string, mixed>
 */
final readonly class FixtureView implements \ArrayAccess, \JsonSerializable, \Stringable
{
    /**
     * @param array<array-key, mixed> $fields
     */
    public function __construct(
        private string $name,
        private array $fields,
        private ?string $identifier = null,
        private bool $lenient = false,
    ) {
    }

    public function __get(string $field): mixed
    {
        return $this->get($field);
    }

    public function __isset(string $field): bool
    {
        return \array_key_exists($field, $this->fields);
    }

    public function __toString(): string
    {
        $id = null !== $this->identifier ? ($this->fields[$this->identifier] ?? null) : null;

        return \is_scalar($id) || $id instanceof \Stringable ? (string) $id : $this->name;
    }

    public function get(string $field): mixed
    {
        if (!\array_key_exists($field, $this->fields)) {
            if ($this->lenient) {
                return 'dry-run:'.$this->name.'.'.$field;
            }

            throw new FixtureException(\sprintf('"%s" has no field "%s" (known: %s). Fields captured from the target are only kept when referenced with "@%1$s.%2$s".', $this->name, $field, implode(', ', array_map(strval(...), array_keys($this->fields)))));
        }

        $value = $this->fields[$field];

        return \is_array($value) && !array_is_list($value) ? new self($this->name.'.'.$field, $value) : $value;
    }

    public function id(): mixed
    {
        return null === $this->identifier ? null : $this->get($this->identifier);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return $this->fields;
    }

    public function offsetExists(mixed $offset): bool
    {
        return \array_key_exists($offset, $this->fields);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->get((string) $offset);
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new \LogicException('Fixture views are read-only.');
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new \LogicException('Fixture views are read-only.');
    }

    /**
     * @return array<array-key, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->fields;
    }
}
