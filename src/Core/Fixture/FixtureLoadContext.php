<?php

declare(strict_types=1);

namespace App\Core\Fixture;

use App\Core\Exception\FixtureException;
use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * State shared by the fixture files of one load: scenario parameters and fixture templates.
 *
 * Parameters ("%customers%") come from the scenario "parameters" and the --param option. A value that is
 * exactly one parameter keeps its type; "%%" is a literal "%".
 */
final class FixtureLoadContext
{
    private const string PARAMETER = '/%%|%([A-Za-z_][A-Za-z0-9_.]*)%/';

    /** @var array<string, array<string, array<string, mixed>>> entity => template => raw fields */
    private array $templates = [];

    /**
     * @param array<string, mixed> $parameters
     */
    public function __construct(private readonly array $parameters = [])
    {
    }

    public function parameter(string $name, string $context = 'fixtures'): mixed
    {
        if (!\array_key_exists($name, $this->parameters)) {
            throw new FixtureException(\sprintf('%s: unknown parameter "%%%s%%". Defined: %s. Write "%%%%" for a literal "%%".', $context, $name, implode(', ', array_keys($this->parameters)) ?: 'none'));
        }

        return $this->parameters[$name];
    }

    /**
     * Replaces parameters in strings, recursively in arrays (keys included).
     */
    public function substitute(mixed $value, string $context): mixed
    {
        if ($value instanceof TaggedValue) {
            return new TaggedValue($value->getTag(), $this->substitute($value->getValue(), $context));
        }
        if (\is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[\is_string($key) ? $this->substituteString($key, $context) : $key] = $this->substitute($item, $context);
            }

            return $result;
        }

        if (!\is_string($value) || !str_contains($value, '%')) {
            return $value;
        }

        if (1 === preg_match('/^%([A-Za-z_][A-Za-z0-9_.]*)%$/', $value, $m)) {
            return $this->parameter($m[1], $context);
        }

        return $this->substituteString($value, $context);
    }

    /**
     * Replaces parameters inside a string (fixture keys, text): the result is always a string.
     */
    public function substituteString(string $value, string $context): string
    {
        if (!str_contains($value, '%')) {
            return $value;
        }

        return (string) preg_replace_callback(self::PARAMETER, function (array $m) use ($context): string {
            if ('%%' === $m[0]) {
                return '%';
            }
            $name = $m[1] ?? '';
            $parameter = $this->parameter($name, $context);

            return \is_scalar($parameter) || $parameter instanceof \Stringable ? (string) $parameter : throw new FixtureException(\sprintf('%s: parameter "%s" is not a scalar and cannot be part of a string.', $context, $name));
        }, $value);
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function addTemplate(string $entity, string $name, array $fields, string $context): void
    {
        if (isset($this->templates[$entity][$name])) {
            throw new FixtureException(\sprintf('%s: template "%s.%s" is defined twice.', $context, $entity, $name));
        }

        $this->templates[$entity][$name] = $fields;
    }

    /**
     * Fields of the templates, left to right, then the fixture's own fields.
     *
     * @param list<string>         $extends
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    public function inherit(string $entity, array $extends, array $fields, string $context): array
    {
        $merged = [];
        foreach ($extends as $template) {
            $base = $this->templates[$entity][$template] ?? throw new FixtureException(\sprintf('%s: unknown template "%s" of "%s" (templates must be defined before use, in an earlier file or above). Known: %s.', $context, $template, $entity, implode(', ', array_keys($this->templates[$entity] ?? [])) ?: 'none'));
            $merged = array_replace($merged, $base);
        }

        return array_replace($merged, $fields);
    }
}
