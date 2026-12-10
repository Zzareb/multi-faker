<?php

declare(strict_types=1);

namespace App\Core\Value;

use Symfony\Component\ExpressionLanguage\ParsedExpression;

/**
 * An ExpressionLanguage expression, parsed once ("<email()>", "=ref('crm.customer', 'alice').email").
 */
final readonly class Expression implements Value
{
    /**
     * @param list<Dependency> $dependencies
     */
    public function __construct(
        public string $source,
        public ParsedExpression $parsed,
        public array $dependencies,
    ) {
    }

    public function dependencies(): array
    {
        return $this->dependencies;
    }
}
