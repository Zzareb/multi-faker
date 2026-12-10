<?php

declare(strict_types=1);

namespace App\Core\Exception;

/**
 * An environment file uses an environment variable that is not set.
 */
final class MissingEnvVarException extends ConfigurationException
{
    public function __construct(string $message, public readonly string $variable)
    {
        parent::__construct($message);
    }
}
