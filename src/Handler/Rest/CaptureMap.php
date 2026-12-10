<?php

declare(strict_types=1);

namespace App\Handler\Rest;

use App\Core\Config\EntityMapping;
use App\Core\Util\Arrays;

/**
 * Which fields a REST step captures, and where from.
 *
 * The entity identifier ("identifier: uuid") is read from "identifier_path" when set, otherwise from
 * the response property of the same name ("$.uuid"). It is only captured when the fixtures do not set
 * it themselves (a "label" chosen in the fixtures needs no capture).
 *
 *   capture:          explicit field => spec map, added to the identifier capture
 *   identifier_path:  '$.data.uuid' | 'header:Location | basename'   (create response)
 *   lookup.identifier_path: '$.uuid'                                  (items found by lookup)
 */
final class CaptureMap
{
    /**
     * @param array<string, mixed> $options step options
     *
     * @return array<string, string> field => capture spec, for create responses
     */
    public static function forCreate(EntityMapping $entity, array $options, bool $needsIdentifier): array
    {
        return self::build($entity, Arrays::stringMap($options['capture'] ?? null), self::path($options['identifier_path'] ?? null), $needsIdentifier);
    }

    /**
     * @param array<string, mixed> $options step options
     *
     * @return array<string, string> field => capture spec, for items found by lookup
     */
    public static function forLookup(EntityMapping $entity, array $options, bool $needsIdentifier): array
    {
        $lookup = Arrays::nullableStringKeyed($options['lookup'] ?? null) ?? [];

        return self::build($entity, Arrays::stringMap($lookup['capture'] ?? null), self::path($lookup['identifier_path'] ?? null), $needsIdentifier);
    }

    /**
     * JSONPath of a top-level property: "$.uuid", or "$['my-id']" for names that need quoting.
     */
    public static function property(string $name): string
    {
        return 1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) ? '$.'.$name : "$['".str_replace("'", "\\'", $name)."']";
    }

    /**
     * @param array<string, string>|null $explicit
     *
     * @return array<string, string>
     */
    private static function build(EntityMapping $entity, ?array $explicit, ?string $identifierPath, bool $needsIdentifier): array
    {
        $captures = $explicit ?? [];

        // An explicit "capture" map without identifier_path means the step does not produce the
        // identifier (e.g. the first step of a multi-step entity capturing an external id).
        $capturesIdentifier = null !== $identifierPath || null === $explicit;
        if ($needsIdentifier && $capturesIdentifier && !isset($captures[$entity->identifier])) {
            $captures[$entity->identifier] = $identifierPath ?? self::property($entity->identifier);
        }

        return $captures;
    }

    private static function path(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }
}
