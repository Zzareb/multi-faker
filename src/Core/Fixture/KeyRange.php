<?php

declare(strict_types=1);

namespace App\Core\Fixture;

use App\Core\Exception\FixtureException;

/**
 * Expands fixture keys: "customer_{1..100}" (numeric range) and "user_{alice, bob}" (list).
 */
final readonly class KeyRange
{
    public const string KEY_PATTERN = '/^[A-Za-z0-9_\-]+$/';

    /**
     * @param list<int|string>|null $values null when the key is not a range
     */
    private function __construct(
        public string $pattern,
        private string $prefix,
        private string $suffix,
        public ?array $values,
    ) {
    }

    public static function parse(string $pattern, string $context): self
    {
        if (1 === preg_match(self::KEY_PATTERN, $pattern)) {
            return new self($pattern, $pattern, '', null);
        }

        if (1 !== preg_match('/^(?<prefix>[A-Za-z0-9_\-]*)\{(?<range>[^{}]+)\}(?<suffix>[A-Za-z0-9_\-]*)$/', $pattern, $m)) {
            throw new FixtureException(\sprintf('%s: invalid fixture key "%s" (letters, digits, "_", "-", and one "{1..10}" or "{a, b}" range).', $context, $pattern));
        }

        if (1 === preg_match('/^\s*(-?\d+)\s*\.\.\s*(-?\d+)\s*$/', $m['range'], $bounds)) {
            [$from, $to] = [(int) $bounds[1], (int) $bounds[2]];
            if ($to < $from) {
                throw new FixtureException(\sprintf('%s: empty range in "%s".', $context, $pattern));
            }
            $values = range($from, $to);
        } else {
            $values = array_map(trim(...), explode(',', $m['range']));
            foreach ($values as $value) {
                if (1 !== preg_match(self::KEY_PATTERN, $value)) {
                    throw new FixtureException(\sprintf('%s: invalid value "%s" in key list "%s".', $context, $value, $pattern));
                }
            }
        }

        return new self($pattern, $m['prefix'], $m['suffix'], $values);
    }

    public function count(): int
    {
        return null === $this->values ? 1 : \count($this->values);
    }

    /**
     * @return \Generator<string, int|string|null> key => current value
     */
    public function keys(): \Generator
    {
        if (null === $this->values) {
            yield $this->prefix => null;

            return;
        }

        foreach ($this->values as $value) {
            yield $this->prefix.$value.$this->suffix => $value;
        }
    }
}
