<?php

declare(strict_types=1);

namespace App\Core\Fixture;

use App\Core\Exception\FixtureException;
use App\Core\Value\Deferred;
use App\Core\Value\ValueCompiler;
use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * Entry point of PHP fixture files:
 *
 *     return static function (FixtureBuilder $f): void {
 *         $f->entity('crm.customer')
 *             ->add('alice', ['email' => 'alice@example.com'])
 *             ->add('customer_{1..100}', [
 *                 'email' => '<unique().safeEmail()>',
 *                 'score' => static fn (ExpressionContext $ctx): int => $ctx->faker()->numberBetween(0, 100),
 *             ]);
 *     };
 *
 * Templates: ->template('base', [...]) then ->add('vip', [...], extends: ['base']).
 * Parameters: $f->param('customers') reads the scenario parameters.
 *
 * Values accept the YAML syntax, or closures receiving an ExpressionContext. A closure calling
 * $ctx->ref() on another entity needs ->dependsOn('app.entity') before ->add().
 */
final readonly class FixtureBuilder
{
    private FixtureSet $set;

    private FixtureLoadContext $context;

    public function __construct(
        private ValueCompiler $compiler,
        private string $source,
        ?FixtureLoadContext $context = null,
    ) {
        $this->set = new FixtureSet();
        $this->context = $context ?? new FixtureLoadContext();
    }

    /**
     * A value written after every entity, like "!deferred" in YAML: 'manager_id' => $f->deferred('@crm.employee.*').
     */
    public static function deferred(mixed $value): TaggedValue
    {
        return new TaggedValue(Deferred::TAG, $value);
    }

    /**
     * A scenario parameter ("parameters:" in the scenario, overridable with --param).
     */
    public function param(string $name): mixed
    {
        return $this->context->parameter($name, $this->source);
    }

    public function entity(string $entity): EntityFixtureBuilder
    {
        if (1 !== preg_match('/^[A-Za-z][A-Za-z0-9_]*\.[A-Za-z][A-Za-z0-9_]*$/', $entity)) {
            throw new FixtureException(\sprintf('%s: invalid entity id "%s" (expected "<app>.<entity>").', $this->source, $entity));
        }

        return new EntityFixtureBuilder($entity, $this);
    }

    /**
     * @internal
     *
     * @param string               $key       may carry flags: "base (template)", "vip (extends base, eu)"
     * @param array<string, mixed> $fields
     * @param list<string>         $dependsOn
     * @param list<string>         $extends
     */
    public function define(string $entity, string $key, array $fields, array $dependsOn, array $extends = [], bool $template = false): void
    {
        $context = \sprintf('%s: %s.%s', $this->source, $entity, $key);
        $key = $this->context->substituteString($key, $context);

        if (1 === preg_match('/^(?<key>.+?)\s*\((?<flags>[^()]*)\)$/', $key, $m)) {
            $key = $m['key'];
            foreach (array_filter(array_map(trim(...), explode(',', $m['flags']))) as $i => $flag) {
                if ('template' === $flag) {
                    $template = true;
                } elseif (str_starts_with($flag, 'extends ')) {
                    $extends[] = trim(substr($flag, 8));
                } elseif ($i > 0 && [] !== $extends) {
                    $extends[] = $flag; // "extends a, b"
                } else {
                    throw new FixtureException(\sprintf('%s: unknown flag "%s" (use "template" or "extends <template>").', $context, $flag));
                }
            }
        }

        $fields = $this->context->substitute($fields, $context);
        \assert(\is_array($fields));
        $normalized = [];
        foreach ($fields as $field => $value) {
            $normalized[(string) $field] = $value;
        }
        $fields = $this->context->inherit($entity, $extends, $normalized, $context);

        if ($template) {
            $this->context->addTemplate($entity, $key, $fields, $context);

            return;
        }

        $compiled = [];
        foreach ($fields as $field => $value) {
            if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_\-]*$/', $field)) {
                throw new FixtureException(\sprintf('%s: invalid field name "%s".', $context, $field));
            }
            $compiled[$field] = $this->compiler->compile($value, $context.'.'.$field);
        }

        $this->set->add(new FixtureDefinition($entity, KeyRange::parse($key, $context), $compiled, $dependsOn, $this->source));
    }

    public function fixtures(): FixtureSet
    {
        return $this->set;
    }
}
