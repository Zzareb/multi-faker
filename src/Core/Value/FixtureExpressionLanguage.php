<?php

declare(strict_types=1);

namespace App\Core\Value;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;

/**
 * ExpressionLanguage used by fixture values.
 *
 * Variables: faker (Faker generator), self (fields evaluated so far).
 * Functions: ref(entity, key), lookup(entity, criteria), current(), uuid(), env(name, default), plus those
 * of tagged providers.
 */
final class FixtureExpressionLanguage extends ExpressionLanguage
{
    public const string PROVIDER_TAG = 'multi_faker.expression_function_provider';

    /** Hidden variable carrying the ExpressionContext to functions. */
    public const string CONTEXT = '__context';

    /** @var list<string> */
    public const array VARIABLES = ['faker', 'self', self::CONTEXT];

    /**
     * @param iterable<ExpressionFunctionProviderInterface> $providers
     */
    public function __construct(
        #[AutowireIterator(self::PROVIDER_TAG)]
        iterable $providers = [],
    ) {
        parent::__construct(null, [...$providers]);
    }

    public function hasFunction(string $name): bool
    {
        return isset($this->functions[$name]);
    }

    protected function registerFunctions(): void
    {
        parent::registerFunctions();

        $this->addFunction($this->function('ref', static fn (array $variables, mixed $entity, mixed $key): FixtureView => self::context($variables)->ref(self::string($entity), self::string($key))));
        $this->addFunction($this->function('lookup', static function (array $variables, mixed $entity, mixed $criteria): FixtureView {
            if (!\is_array($criteria)) {
                throw new \InvalidArgumentException('lookup() expects a map of criteria: lookup(\'crm.customer\', {email: \'x@y.z\'}).');
            }
            $map = [];
            foreach ($criteria as $field => $value) {
                $map[(string) $field] = $value;
            }

            return self::context($variables)->lookup(self::string($entity), $map);
        }));
        $this->addFunction($this->function('current', static fn (array $variables): int|string|null => self::context($variables)->current()));
        $this->addFunction($this->function('uuid', static fn (array $variables): string => self::context($variables)->uuid()));
        $this->addFunction($this->function('env', static function (array $variables, mixed $name, mixed $default = null): mixed {
            $value = $_SERVER[self::string($name)] ?? $_ENV[self::string($name)] ?? getenv(self::string($name));

            return false === $value ? $default : $value;
        }));
    }

    private function function(string $name, \Closure $evaluator): ExpressionFunction
    {
        return new ExpressionFunction($name, static fn (): never => throw new \LogicException('Fixture expressions are evaluated, not compiled.'), $evaluator);
    }

    /**
     * @param array<mixed> $variables
     */
    private static function context(array $variables): ExpressionContext
    {
        $context = $variables[self::CONTEXT] ?? null;
        if (!$context instanceof ExpressionContext) {
            throw new \LogicException('Fixture expressions must be evaluated with an ExpressionContext.');
        }

        return $context;
    }

    private static function string(mixed $value): string
    {
        return \is_scalar($value) || $value instanceof \Stringable ? (string) $value : throw new \InvalidArgumentException(\sprintf('Expected a string, got %s.', get_debug_type($value)));
    }
}
