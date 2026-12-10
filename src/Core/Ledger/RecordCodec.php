<?php

declare(strict_types=1);

namespace App\Core\Ledger;

/**
 * JSON encoding of records that keeps dates as dates.
 */
final class RecordCodec
{
    private const string DATE = '@datetime';

    /**
     * @param array<string, mixed> $record
     */
    public static function encode(array $record): string
    {
        return json_encode(self::normalize($record), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @return array<string, mixed>
     */
    public static function decode(string $json): array
    {
        $data = self::denormalize(json_decode($json, true, flags: \JSON_THROW_ON_ERROR));
        $record = [];
        foreach (\is_array($data) ? $data : [] as $field => $value) {
            $record[(string) $field] = $value;
        }

        return $record;
    }

    private static function normalize(mixed $value): mixed
    {
        return match (true) {
            \is_array($value) => array_map(self::normalize(...), $value),
            $value instanceof \DateTimeInterface => [self::DATE => $value->format('Y-m-d\TH:i:s.uP')],
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \JsonSerializable => self::normalize($value->jsonSerialize()),
            $value instanceof \Stringable => (string) $value,
            \is_object($value) => get_object_vars($value),
            default => $value,
        };
    }

    private static function denormalize(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        if (1 === \count($value) && \is_string($value[self::DATE] ?? null)) {
            return new \DateTimeImmutable($value[self::DATE]);
        }

        return array_map(self::denormalize(...), $value);
    }
}
