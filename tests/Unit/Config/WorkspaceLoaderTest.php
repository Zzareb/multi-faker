<?php

declare(strict_types=1);

namespace App\Tests\Unit\Config;

use App\Core\Config\EnvVarInterpolator;
use App\Core\Config\WorkspaceLoader;
use App\Core\Exception\MissingEnvVarException;
use App\Core\Handler\HandlerRegistry;
use App\Handler\Dbal\DbalHandlerFactory;
use PHPUnit\Framework\TestCase;

final class WorkspaceLoaderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/multi-faker-workspace-'.bin2hex(random_bytes(4));
        mkdir($this->directory.'/apps', 0o777, true);
        mkdir($this->directory.'/environments');
        file_put_contents($this->directory.'/apps/crm.yaml', "connections:\n  db: { type: dbal }\nentities: {}\n");
        file_put_contents($this->directory.'/apps/catalog.yaml', "connections:\n  db: { type: dbal }\nentities: {}\n");
        file_put_contents($this->directory.'/environments/local.yaml', <<<'YAML'
            production: false
            allowed_hosts: ['${HOSTS:-localhost}']
            connections:
              crm.db: { url: '${CRM_DB_URL}' }
              catalog.db: { url: '${CATALOG_DB_URL}' }
            YAML);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), [...glob($this->directory.'/*/*') ?: []]);
        array_map(rmdir(...), [$this->directory.'/apps', $this->directory.'/environments', $this->directory]);
    }

    public function testOnlyTheConnectionsInUseNeedTheirVariables(): void
    {
        $workspace = new WorkspaceLoader($this->directory, new HandlerRegistry([new DbalHandlerFactory()]), new EnvVarInterpolator(
            static fn (string $name): ?string => ['CRM_DB_URL' => 'sqlite:///crm.sqlite'][$name] ?? null,
        ));

        $environment = $workspace->environment('local');
        self::assertSame(['localhost'], $environment->allowedHosts);
        self::assertSame(['url' => 'sqlite:///crm.sqlite'], $workspace->connections($environment, ['crm.db'])['crm.db']->options);

        $this->expectException(MissingEnvVarException::class);
        $this->expectExceptionMessageIsOrContains('environment variable "CATALOG_DB_URL" is not set');
        $workspace->connections($environment);
    }
}
