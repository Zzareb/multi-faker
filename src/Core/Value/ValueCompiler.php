<?php

declare(strict_types=1);

namespace App\Core\Value;

use App\Core\Exception\FixtureException;
use Symfony\Component\ExpressionLanguage\Node\ConstantNode;
use Symfony\Component\ExpressionLanguage\Node\FunctionNode;
use Symfony\Component\ExpressionLanguage\Node\Node;
use Symfony\Component\ExpressionLanguage\SyntaxError;
use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * Compiles raw fixture values (from YAML or PHP) into Value trees, once per fixture definition.
 *
 *   alice@example.com                  literal ("{current}" is replaced by the range value)
 *
 *   @crm.customer.alice                identifier of another fixture
 *
 *   @crm.customer.alice.email          a field of another fixture (any field, written or captured)
 *
 *   @crm.customer.customer_{current}   reference following a range
 *
 *   @crm.customer.*                    a random crm.customer (stable for a given seed)
 *
 *   @crm.customer[email=ops@acme.test] an existing record of the target, found by field values
 *   <email()>                          Faker formatter, keeps its type when it is the whole value
 *   Dear <firstName()> <lastName()>    interpolation
 *   <current()> <uuid()> <self.email>  any expression between < and >
 *   =ref('crm.customer', 'c_' ~ current()).email   ExpressionLanguage expression
 *   !deferred '@crm.employee.boss'     set after every entity is written (breaks cycles)
 *   \@not-a-ref  \=not-an-expr  \<b>   escapes
 */
final readonly class ValueCompiler
{
    public const string LOOKUP_PATTERN = '/^@(?<entity>[A-Za-z][A-Za-z0-9_]*\.[A-Za-z][A-Za-z0-9_]*)\[(?<criteria>[^\]]+)\](?<path>(?:\.[A-Za-z0-9_\-]+)*)$/';

    public const string REFERENCE_PATTERN = '/^@(?<entity>[A-Za-z][A-Za-z0-9_]*\.[A-Za-z][A-Za-z0-9_]*)\.(?<key>[A-Za-z0-9_\-{}*]+)(?<path>(?:\.[A-Za-z0-9_\-]+)*)$/';

    public function __construct(private FixtureExpressionLanguage $expressionLanguage)
    {
    }

    public function compile(mixed $raw, string $context): Value
    {
        if ($raw instanceof Value) {
            return $raw;
        }
        if ($raw instanceof \Closure) {
            return new Callback($raw);
        }
        if ($raw instanceof TaggedValue) {
            if (Deferred::TAG !== $raw->getTag()) {
                throw new FixtureException(\sprintf('%s: unknown tag "!%s" (supported: !%s).', $context, $raw->getTag(), Deferred::TAG));
            }

            return new Deferred($this->compile($raw->getValue(), $context));
        }
        if (\is_array($raw)) {
            $items = [];
            foreach ($raw as $key => $item) {
                $items[$key] = $this->compile($item, $context.'.'.$key);
                // Only top-level fields are written again once every entity is written.
                if ($items[$key] instanceof Deferred) {
                    throw new FixtureException(\sprintf('%s.%s: !deferred is only allowed on a field of the fixture, not inside a map or a list.', $context, $key));
                }
            }

            return new ArrayValue($items);
        }
        if (!\is_string($raw)) {
            return new Literal($raw);
        }

        if (str_starts_with($raw, '\\@') || str_starts_with($raw, '\\=')) {
            return new Literal(substr($raw, 1));
        }
        if (str_starts_with($raw, '@')) {
            return 1 === preg_match(self::LOOKUP_PATTERN, $raw, $match) ? $this->lookup($raw, $match, $context) : $this->reference($raw, $context);
        }
        if (str_starts_with($raw, '=')) {
            return $this->expression(substr($raw, 1), $context);
        }

        $parts = $this->interpolate($raw, $context);
        if (1 === \count($parts) && $parts[0] instanceof Expression) {
            return $parts[0];
        }
        $texts = array_filter($parts, \is_string(...));
        if (\count($texts) === \count($parts)) {
            return new Literal(implode('', $texts));
        }

        return new Interpolation($parts);
    }

    public function expression(string $source, string $context): Expression
    {
        try {
            $parsed = $this->expressionLanguage->parse($source, FixtureExpressionLanguage::VARIABLES);
        } catch (SyntaxError $e) {
            throw new FixtureException(\sprintf('%s: invalid expression "%s": %s', $context, $source, $e->getMessage()), previous: $e);
        }

        return new Expression($source, $parsed, $this->dependenciesOf($parsed->getNodes(), $source, $context));
    }

    private function reference(string $raw, string $context): Reference
    {
        if (1 !== preg_match(self::REFERENCE_PATTERN, $raw, $match)) {
            throw new FixtureException(\sprintf('%s: invalid reference "%s": expected "@<app>.<entity>.<key>[.<field>...]" (escape a literal "@" as "\@").', $context, $raw));
        }

        $path = '' === $match['path'] ? [] : explode('.', substr($match['path'], 1));

        return new Reference($match['entity'], $match['key'], $path, $raw);
    }

    /**
     * @param array<array-key, string> $match
     */
    private function lookup(string $raw, array $match, string $context): Lookup
    {
        $criteria = [];
        foreach (explode(',', $match['criteria']) as $criterion) {
            if (1 !== preg_match('/^\s*([A-Za-z_][A-Za-z0-9_\-]*)\s*=\s*(.*?)\s*$/', $criterion, $m)) {
                throw new FixtureException(\sprintf('%s: invalid lookup "%s": expected "@<app>.<entity>[field=value, ...]".', $context, $raw));
            }
            $criteria[$m[1]] = trim($m[2], '\'"');
        }
        $path = '' === $match['path'] ? [] : explode('.', substr($match['path'], 1));

        return new Lookup($match['entity'], $criteria, $path, $raw);
    }

    /**
     * Splits "text <expr> text" into parts.
     *
     * @return list<string|Expression>
     */
    private function interpolate(string $raw, string $context): array
    {
        $parts = [];
        $text = '';
        $length = \strlen($raw);

        for ($i = 0; $i < $length; ++$i) {
            $char = $raw[$i];
            if ('\\' === $char && '<' === ($raw[$i + 1] ?? null)) {
                $text .= '<';
                ++$i;
                continue;
            }
            if ('<' === $char && 1 === preg_match('/[A-Za-z_]/', $raw[$i + 1] ?? '') && null !== ($end = $this->closingBracket($raw, $i + 1))) {
                if ('' !== $text) {
                    $parts[] = $text;
                    $text = '';
                }
                $parts[] = $this->expression($this->shorthand(substr($raw, $i + 1, $end - $i - 1)), $context);
                $i = $end;
                continue;
            }
            $text .= $char;
        }

        if ('' !== $text) {
            $parts[] = $text;
        }

        return $parts;
    }

    /**
     * "<email()>" and "<email>" are Faker shortcuts for "faker.email()" and "faker.email".
     */
    private function shorthand(string $inner): string
    {
        $inner = trim($inner);
        if (1 === preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*(\(|$)/', $inner, $m)
            && !\in_array($m[1], FixtureExpressionLanguage::VARIABLES, true)
            && !$this->expressionLanguage->hasFunction($m[1])
            && !\in_array(strtolower($m[1]), ['true', 'false', 'null'], true)) {
            return 'faker.'.$inner;
        }

        return $inner;
    }

    /**
     * Position of the ">" closing the expression starting at $start, null when there is none.
     */
    private function closingBracket(string $raw, int $start): ?int
    {
        $depth = 0;
        $quote = null;
        $length = \strlen($raw);

        for ($i = $start; $i < $length; ++$i) {
            $char = $raw[$i];
            if (null !== $quote) {
                if ('\\' === $char) {
                    ++$i;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            match ($char) {
                '"', "'" => $quote = $char,
                '(', '[', '{' => ++$depth,
                ')', ']', '}' => --$depth,
                default => null,
            };
            if ('>' === $char && 0 === $depth) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Finds ref('app.entity', key) calls. The entity must be a literal; the key may be dynamic.
     *
     * @return list<Dependency>
     */
    private function dependenciesOf(Node $node, string $source, string $context): array
    {
        $dependencies = [];
        if ($node instanceof FunctionNode && 'lookup' === $node->attributes['name']) {
            $argumentsNode = $node->nodes['arguments'] ?? null;
            $entity = $argumentsNode instanceof Node ? (array_values($argumentsNode->nodes)[0] ?? null) : null;
            if (!$entity instanceof ConstantNode || !\is_string($entity->attributes['value']) || 1 !== preg_match('/^[A-Za-z][A-Za-z0-9_]*\.[A-Za-z][A-Za-z0-9_]*$/', $entity->attributes['value'])) {
                throw new FixtureException(\sprintf('%s: in "%s", the first argument of lookup() must be a literal entity id like \'crm.customer\'.', $context, $source));
            }
            $dependencies[] = new Dependency($entity->attributes['value'], null, Dependency::ALL_FIELDS, external: true);
        }
        if ($node instanceof FunctionNode && 'ref' === $node->attributes['name']) {
            $argumentsNode = $node->nodes['arguments'] ?? null;
            $arguments = $argumentsNode instanceof Node ? array_values($argumentsNode->nodes) : [];
            $entity = $arguments[0] ?? null;
            if (!$entity instanceof ConstantNode || !\is_string($entity->attributes['value']) || 1 !== preg_match('/^[A-Za-z][A-Za-z0-9_]*\.[A-Za-z][A-Za-z0-9_]*$/', $entity->attributes['value'])) {
                throw new FixtureException(\sprintf('%s: in "%s", the first argument of ref() must be a literal entity id like \'crm.customer\'.', $context, $source));
            }
            $key = $arguments[1] ?? null;
            $dependencies[] = new Dependency(
                $entity->attributes['value'],
                $key instanceof ConstantNode && \is_string($key->attributes['value']) ? $key->attributes['value'] : null,
                Dependency::ALL_FIELDS,
            );
        }

        foreach ($node->nodes as $child) {
            if ($child instanceof Node) {
                $dependencies = [...$dependencies, ...$this->dependenciesOf($child, $source, $context)];
            }
        }

        return $dependencies;
    }
}
