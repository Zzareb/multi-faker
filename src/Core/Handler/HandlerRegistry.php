<?php

declare(strict_types=1);

namespace App\Core\Handler;

use App\Core\Config\ConnectionDefinition;
use App\Core\Exception\ConfigurationException;
use App\Core\Util\Arrays;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\OptionsResolver\Exception\ExceptionInterface as OptionsException;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Knows every handler type and validates their options.
 */
final class HandlerRegistry
{
    /** @var array<string, HandlerFactoryInterface> */
    private array $factories = [];

    /**
     * @param iterable<HandlerFactoryInterface> $factories
     */
    public function __construct(
        #[AutowireIterator(HandlerFactoryInterface::TAG)]
        iterable $factories,
    ) {
        foreach ($factories as $factory) {
            $this->factories[$factory::type()] = $factory;
        }
    }

    public function has(string $type): bool
    {
        return isset($this->factories[$type]);
    }

    public function get(string $type): HandlerFactoryInterface
    {
        return $this->factories[$type] ?? throw new ConfigurationException(\sprintf('Unknown handler type "%s". Available: %s.', $type, implode(', ', array_keys($this->factories))));
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function resolveStepOptions(string $type, array $options, string $context): array
    {
        $resolver = new OptionsResolver();
        $this->get($type)->configureStep($resolver);

        try {
            return Arrays::stringKeyed($resolver->resolve($options));
        } catch (OptionsException $e) {
            throw new ConfigurationException(\sprintf('%s: %s', $context, $e->getMessage()), previous: $e);
        }
    }

    public function connect(ConnectionDefinition $connection): ConnectionHandlerInterface
    {
        $factory = $this->get($connection->type);
        $resolver = new OptionsResolver();
        $factory->configureConnection($resolver);

        try {
            $options = Arrays::stringKeyed($resolver->resolve($connection->options));
        } catch (OptionsException $e) {
            throw new ConfigurationException(\sprintf('Connection "%s": %s', $connection->id(), $e->getMessage()), previous: $e);
        }

        return $factory->connect($connection, $options);
    }
}
