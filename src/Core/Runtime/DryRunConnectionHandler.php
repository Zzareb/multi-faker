<?php

declare(strict_types=1);

namespace App\Core\Runtime;

use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use App\Core\Config\WriteMode;
use App\Core\Handler\ConnectionHandlerInterface;
use App\Core\Handler\HandlerFactoryInterface;
use App\Core\Handler\WriteItem;

/**
 * Writes nothing; fakes captured fields (identifiers...) so that references can be resolved and previewed.
 */
final readonly class DryRunConnectionHandler implements ConnectionHandlerInterface
{
    public function __construct(private HandlerFactoryInterface $factory)
    {
    }

    public function targetHosts(): array
    {
        return [];
    }

    public function begin(): void
    {
    }

    public function commit(): void
    {
    }

    public function rollBack(): void
    {
    }

    public function truncate(EntityMapping $entity, StepMapping $step): void
    {
    }

    public function write(EntityMapping $entity, StepMapping $step, WriteMode $mode, array $items): array
    {
        $fields = $this->factory->capturedFields($entity, $step);

        return array_map(static function (WriteItem $item) use ($fields): array {
            $captured = [];
            foreach ($fields as $field) {
                if (null === ($item->record[$field] ?? null)) {
                    $captured[$field] = 'dry-run:'.$item->fixtureId.'.'.$field;
                }
            }

            return $captured;
        }, $items);
    }

    public function find(EntityMapping $entity, StepMapping $step, array $criteria): array
    {
        return [...$criteria, $entity->identifier => 'dry-run:'.$entity->id().'['.http_build_query($criteria, '', ',').']'];
    }

    public function update(EntityMapping $entity, StepMapping $step, array $items): void
    {
    }

    public function delete(EntityMapping $entity, StepMapping $step, array $items): void
    {
    }

    public function close(): void
    {
    }
}
