<?php

declare(strict_types=1);

use App\Core\Fixture\FixtureBuilder;
use App\Core\Value\ExpressionContext;

/*
 * PHP fixtures: the same syntax as YAML, plus closures for logic that is awkward in YAML.
 * A closure reading other fixtures with $ctx->ref() must declare them with dependsOn().
 */
return static function (FixtureBuilder $f): void {
    $f->entity('billing.invoice')
        ->dependsOn('billing.account', 'crm.agent')
        ->add('invoice_{1..200}', [
            'number' => static fn (ExpressionContext $ctx): string => sprintf('INV-%s-%05d', date('Y'), $ctx->current()),
            'account_id' => '@billing.account.*',
            'amount_cents' => '<numberBetween(1000, 500000)>',
            'issued_at' => '<dateTimeBetween("-1 year")>',
            'status' => static function (ExpressionContext $ctx): string {
                $issued = $ctx->self()->issued_at;

                return $issued instanceof DateTimeInterface && $issued < new DateTimeImmutable('-6 months')
                    ? $ctx->faker()->randomElement(['paid', 'paid', 'overdue'])
                    : $ctx->faker()->randomElement(['draft', 'sent', 'paid']);
            },
            'sales_agent' => static fn (ExpressionContext $ctx): string => $ctx->ref('crm.agent', 'agent_*')->username,
            // An existing row of the target, found by field values (see docker/demo/billing.sql).
            'currency_id' => '@billing.currency[code=EUR]',
        ]);
};
