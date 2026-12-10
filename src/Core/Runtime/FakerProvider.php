<?php

declare(strict_types=1);

namespace App\Core\Runtime;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Marker for services whose public methods become Faker formatters: a "siret()" method of a
 * provider is usable as "<siret()>" in fixtures.
 */
#[AutoconfigureTag(self::TAG)]
interface FakerProvider
{
    public const string TAG = 'multi_faker.faker_provider';
}
