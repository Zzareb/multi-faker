<?php

declare(strict_types=1);

namespace App\Ledger;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * Tables of the run ledger, in the tool's own database.
 */
final class LedgerSchema
{
    public const string RUN = 'mf_run';
    public const string ENTITY = 'mf_run_entity';
    public const string FIXTURE = 'mf_run_fixture';

    /**
     * @return list<Table>
     */
    public static function tables(): array
    {
        return [
            self::table(self::RUN, [
                'id' => [Types::STRING, 36],
                'scenario' => [Types::STRING, 100],
                'environment' => [Types::STRING, 100],
                'seed' => [Types::INTEGER],
                'status' => [Types::STRING, 20],
                'request' => [Types::TEXT],
                'total' => [Types::INTEGER],
                'error' => [Types::TEXT, null, true],
                'started_at' => [Types::DATETIME_IMMUTABLE],
                'finished_at' => [Types::DATETIME_IMMUTABLE, null, true],
            ], ['id'], ['started_at']),
            self::table(self::ENTITY, [
                'run_id' => [Types::STRING, 36],
                'entity' => [Types::STRING, 200],
                'position' => [Types::INTEGER],
                'fixtures' => [Types::INTEGER],
                'status' => [Types::STRING, 20],
                'mode' => [Types::STRING, 20, true],
                'written' => [Types::INTEGER],
            ], ['run_id', 'entity']),
            self::table(self::FIXTURE, [
                'run_id' => [Types::STRING, 36],
                'entity' => [Types::STRING, 200],
                'fixture_key' => [Types::STRING, 255],
                'record' => [Types::TEXT],
                'existed' => [Types::BOOLEAN],
            ], ['run_id', 'entity', 'fixture_key']),
        ];
    }

    public static function create(Connection $connection): void
    {
        $schemaManager = $connection->createSchemaManager();
        foreach (self::tables() as $table) {
            $schemaManager->createTable($table);
        }
    }

    /**
     * @param non-empty-string                                                  $name
     * @param array<non-empty-string, array{0: string, 1?: int|null, 2?: bool}> $columns    name => [type, length, nullable]
     * @param non-empty-list<non-empty-string>                                  $primaryKey
     * @param list<non-empty-string>                                            $index
     */
    private static function table(string $name, array $columns, array $primaryKey, array $index = []): Table
    {
        $editor = Table::editor()->setUnquotedName($name);
        foreach ($columns as $column => $definition) {
            $editor->addColumn(
                Column::editor()
                    ->setUnquotedName($column)
                    ->setTypeName($definition[0])
                    ->setLength($definition[1] ?? null)
                    ->setNotNull(!($definition[2] ?? false))
                    ->create(),
            );
        }
        $editor->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames(...$primaryKey)->create());
        if ([] !== $index) {
            $editor->addIndex(Index::editor()->setUnquotedName($name.'_'.implode('_', $index).'_idx')->setUnquotedColumnNames(...$index)->create());
        }

        return $editor->create();
    }
}
