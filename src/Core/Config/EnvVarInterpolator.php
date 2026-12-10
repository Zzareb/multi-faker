<?php

declare(strict_types=1);

namespace App\Core\Config;

use App\Core\Exception\MissingEnvVarException;

/**
 * Replaces ${NAME} and ${NAME:-default} in environment files with environment variable values.
 *
 * A value that is exactly one placeholder keeps the variable as a string; "$${" escapes a literal "${".
 */
final readonly class EnvVarInterpolator
{
    private const string PATTERN = '/(?<!\$)\$\{(?<name>[A-Za-z_][A-Za-z0-9_]*)(?::-(?<default>[^}]*))?\}/';

    /**
     * @param \Closure(string): (string|null)|null $lookup
     */
    public function __construct(private ?\Closure $lookup = null)
    {
    }

    public function interpolate(mixed $value, string $context): mixed
    {
        if (\is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = $this->interpolate($item, $context);
            }

            return $result;
        }

        if (!\is_string($value) || !str_contains($value, '${')) {
            return $value;
        }

        $result = preg_replace_callback(self::PATTERN, function (array $match) use ($context): string {
            $resolved = $this->lookup($match['name']);
            if (null !== $resolved) {
                return $resolved;
            }
            if (isset($match['default'])) {
                return $match['default'];
            }

            throw new MissingEnvVarException(\sprintf('%s: environment variable "%s" is not set (use "${%s:-default}" to provide a default).', $context, $match['name'], $match['name']), $match['name']);
        }, $value);

        return str_replace('$${', '${', (string) $result);
    }

    private function lookup(string $name): ?string
    {
        if ($this->lookup instanceof \Closure) {
            return ($this->lookup)($name);
        }

        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return \is_scalar($value) && false !== $value ? (string) $value : null;
    }
}
