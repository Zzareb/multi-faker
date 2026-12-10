<?php

declare(strict_types=1);

namespace App\Core\Util;

/**
 * Narrows arrays read from YAML, options resolvers and JSON to the shapes the engine uses.
 */
final class Arrays
{
    /**
     * @param array<mixed> $array
     *
     * @return array<string, mixed>
     */
    public static function stringKeyed(array $array): array
    {
        $result = [];
        foreach ($array as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function nullableStringKeyed(mixed $value): ?array
    {
        return \is_array($value) ? self::stringKeyed($value) : null;
    }

    /**
     * @return list<string>
     */
    public static function stringList(mixed $value): array
    {
        return \is_array($value) ? array_values(array_map(static fn (mixed $v): string => \is_scalar($v) ? (string) $v : '', $value)) : [];
    }

    /**
     * @return list<int>|null null when $value is not an array
     */
    public static function nullableIntList(mixed $value): ?array
    {
        return \is_array($value) ? array_values(array_map(static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0, $value)) : null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function mapOfMaps(mixed $value): array
    {
        $result = [];
        foreach (\is_array($value) ? $value : [] as $key => $item) {
            $result[(string) $key] = \is_array($item) ? self::stringKeyed($item) : [];
        }

        return $result;
    }

    /**
     * @return array<string, string>|null null when $value is not an array
     */
    public static function stringMap(mixed $value): ?array
    {
        if (!\is_array($value)) {
            return null;
        }

        $result = [];
        foreach ($value as $key => $item) {
            $result[(string) $key] = \is_scalar($item) ? (string) $item : '';
        }

        return $result;
    }

    /**
     * A string read from a database row or decoded JSON; integers are converted.
     */
    public static function string(mixed $value): string
    {
        return match (true) {
            \is_string($value) => $value,
            \is_int($value) => (string) $value,
            default => throw new \UnexpectedValueException(\sprintf('Expected a string, got %s.', get_debug_type($value))),
        };
    }
}
