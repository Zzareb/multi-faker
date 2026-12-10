<?php

declare(strict_types=1);

namespace App\Handler\Dbal;

use App\Core\Config\ConnectionDefinition;
use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use App\Core\Handler\ConnectionHandlerInterface;
use App\Core\Handler\HandlerFactoryInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Direct SQL inserts through Doctrine DBAL (PostgreSQL, MySQL/MariaDB, SQLite).
 *
 * Connection options (environment file):
 *   url: postgresql://user:pass@host:5432/db?serverVersion=16
 *
 * Step options (app file):
 *   table:     customer            (schema-qualified names allowed: billing.account)
 *   columns:   {firstName: first_name}   field => column when they differ
 *   returning: {id: id, number: invoice_number}   field => column captured after insert; by default
 *              the identifier is captured when fixtures do not set it
 *   match_by:  sso_id                  field locating rows for deferred updates and teardown (default: identifier)
 */
final class DbalHandlerFactory implements HandlerFactoryInterface
{
    private const array SCHEMES = [
        'postgres' => 'pdo_pgsql',
        'postgresql' => 'pdo_pgsql',
        'pgsql' => 'pdo_pgsql',
        'mysql' => 'pdo_mysql',
        'mariadb' => 'pdo_mysql',
        'sqlite' => 'pdo_sqlite',
    ];

    public static function type(): string
    {
        return 'dbal';
    }

    public function configureConnection(OptionsResolver $resolver): void
    {
        $resolver
            ->define('url')->required()->allowedTypes('string')
            ->info('Database URL: postgresql://, mysql://, mariadb://, sqlite:///path')
        ;
    }

    public function configureStep(OptionsResolver $resolver): void
    {
        $resolver
            ->define('table')->required()->allowedTypes('string')
            ->define('columns')->default([])->allowedTypes('string[]')
            ->define('returning')->default(null)->allowedTypes('null', 'string[]')
            ->define('match_by')->default(null)->allowedTypes('null', 'string')
                ->info('Field locating this step\'s row for deferred updates and teardown; default: the identifier.')
        ;
    }

    public function capturedFields(EntityMapping $entity, StepMapping $step): array
    {
        $returning = $step->options['returning'] ?? null;

        return \is_array($returning) ? array_map(strval(...), array_keys($returning)) : [$entity->identifier];
    }

    public function connect(ConnectionDefinition $connection, array $options): ConnectionHandlerInterface
    {
        \assert(\is_string($options['url']));
        $params = new DsnParser(self::SCHEMES)->parse($options['url']);

        return new DbalConnectionHandler(DriverManager::getConnection($params), $connection->id());
    }
}
