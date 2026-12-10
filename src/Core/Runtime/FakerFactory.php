<?php

declare(strict_types=1);

namespace App\Core\Runtime;

use Faker\Factory;
use Faker\Generator;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Creates Faker generators with the application's custom providers.
 */
final readonly class FakerFactory
{
    /**
     * @param iterable<FakerProvider> $providers
     */
    public function __construct(
        #[AutowireIterator(FakerProvider::TAG)]
        private iterable $providers = [],
    ) {
    }

    public function create(string $locale): Generator
    {
        $generator = Factory::create($locale);
        foreach ($this->providers as $provider) {
            $generator->addProvider($provider);
        }

        return $generator;
    }
}
