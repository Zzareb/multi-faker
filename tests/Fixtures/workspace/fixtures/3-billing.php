<?php

declare(strict_types=1);

use App\Core\Fixture\FixtureBuilder;
use App\Core\Value\ExpressionContext;

return static function (FixtureBuilder $f): void {
    $f->entity('billing.account')->add('account_{1..10}', [
        'number' => 'ACC-{current}',
        'crm_customer_id' => '@crm.customer.customer_{current}',
        'email' => '@crm.customer.customer_{current}.email',
    ]);

    $f->entity('billing.invoice')
        ->dependsOn('crm.agent')
        ->add('invoice_{1..5}', [
            'number' => static fn (ExpressionContext $ctx): string => 'INV-'.$ctx->current(),
            'account_id' => '@billing.account.account_{current}',
            'agent_sso_id' => static fn (ExpressionContext $ctx): mixed => $ctx->ref('crm.agent', 'agent_1')->sso_id,
        ]);
};
