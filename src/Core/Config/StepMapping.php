<?php

declare(strict_types=1);

namespace App\Core\Config;

/**
 * One write operation of an entity: which connection, which fields, handler-specific options.
 *
 * Most entities have a single step. Composite entities chain several (e.g. create the user in the
 * identity provider through REST, then insert its profile row in an app database with the captured id).
 */
final readonly class StepMapping
{
    /**
     * @param list<string>|null    $fields  fields of the record sent by this step; null means every
     *                                      fixture field not starting with "_"
     * @param array<string, mixed> $options handler-specific options, already validated by the handler
     */
    public function __construct(
        public string $connection,
        public ?array $fields,
        public array $options,
    ) {
    }

    /**
     * Builds the payload of this step from the full record.
     *
     * @param array<string, mixed> $record    fixture fields plus captures of previous steps
     * @param list<string>         $ownFields fields declared by the fixture itself
     *
     * @return array<string, mixed>
     */
    public function project(array $record, array $ownFields): array
    {
        $fields = $this->fields ?? array_values(array_filter($ownFields, static fn (string $f): bool => !str_starts_with($f, '_')));
        $payload = [];
        foreach ($fields as $field) {
            if (\array_key_exists($field, $record)) {
                $payload[$field] = $record[$field];
            }
        }

        return $payload;
    }
}
