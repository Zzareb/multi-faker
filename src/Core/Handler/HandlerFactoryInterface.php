<?php

declare(strict_types=1);

namespace App\Core\Handler;

use App\Core\Config\ConnectionDefinition;
use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A data integration handler type ("dbal", "rest"...). Implement it and register it as a service
 * (autoconfiguration tags it) to support a new kind of target.
 */
#[AutoconfigureTag(self::TAG)]
interface HandlerFactoryInterface
{
    public const string TAG = 'multi_faker.handler';

    /**
     * The value of "type" in the app connection definitions.
     */
    public static function type(): string;

    /**
     * Declares and validates connection options (app file merged with environment file).
     */
    public function configureConnection(OptionsResolver $resolver): void;

    /**
     * Declares and validates the handler-specific keys of an entity step (table, endpoint...).
     */
    public function configureStep(OptionsResolver $resolver): void;

    /**
     * Fields a step captures from its target (used by dry runs to fake them).
     *
     * @return list<string>
     */
    public function capturedFields(EntityMapping $entity, StepMapping $step): array;

    /**
     * @param array<string, mixed> $options resolved by configureConnection()
     */
    public function connect(ConnectionDefinition $connection, array $options): ConnectionHandlerInterface;
}
