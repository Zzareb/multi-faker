<?php

declare(strict_types=1);

namespace App\Scaffold;

use App\Handler\Rest\Auth\AuthType;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Writes the YAML of a new connector: its app file, and its entry in the "connections" of an environment.
 * Values that differ per machine are environment variables, listed by variables().
 */
final class ConnectorScaffolder
{
    public function appFile(Connector $connector): string
    {
        $yaml = \sprintf("# Where \"%s\" points is set in environments/<env>.yaml.\n", $connector->id());
        if (null !== $connector->description) {
            $yaml .= 'description: '.Yaml::dump($connector->description)."\n";
        }
        $yaml .= \sprintf("connections:\n  %s: { type: %s }\n\n", $connector->connection, $connector->type->value);

        if ([] === $connector->entities) {
            return $yaml."# Each entity says where its fixtures are written: a table, an endpoint or a mutation.\nentities: {}\n";
        }

        $yaml .= "entities:\n";
        foreach ($connector->entities as $i => $entity) {
            $yaml .= (0 === $i ? '' : "\n").match ($connector->type) {
                ConnectorType::Dbal => $this->dbalEntity($connector, $entity),
                ConnectorType::Rest => $this->restEntity($connector, $entity),
                ConnectorType::GraphQl => $this->graphQlEntity($connector, $entity),
            };
        }

        return $yaml;
    }

    /**
     * The entry of the connection in the "connections" map of an environment.
     *
     * @param string $indent one level of indentation, as the environment file uses it
     */
    public function environmentEntry(Connector $connector, string $indent = '  '): string
    {
        $var = static fn (string $suffix): string => \sprintf("'\${%s_%s}'", $connector->variablePrefix(), $suffix);
        $lines = [$connector->id().':'];
        $lines[] = match ($connector->type) {
            ConnectorType::Dbal => 'url: '.$var('URL'),
            ConnectorType::Rest => 'base_uri: '.$var('URL'),
            ConnectorType::GraphQl => 'endpoint: '.$var('URL'),
        };
        if ([] !== $connector->headers) {
            $lines[] = 'headers: '.Yaml::dump($connector->headers, 0);
        }
        $auth = $connector->auth;
        if (AuthType::Bearer === $auth) {
            $lines[] = 'auth: { type: bearer, token: '.$var('TOKEN').' }';
        } elseif (AuthType::ApiKey === $auth) {
            $lines[] = 'auth: { type: api_key, header: X-Api-Key, key: '.$var('KEY').' }';
        } elseif ($auth->usesTokenEndpoint()) {
            $lines[] = 'auth:';
            $lines[] = $indent.'type: '.$auth->value;
            $lines[] = $connector->issuer
                ? $indent.'issuer: '.$var('ISSUER')
                : $indent.'token_endpoint: '.$var('TOKEN_ENDPOINT').'   # or issuer: <url>, to use OIDC discovery';
            $lines[] = $indent.'client_id: '.$var('CLIENT_ID');
            $lines[] = $indent.'client_secret: '.$var('CLIENT_SECRET');
            if (AuthType::Password === $auth) {
                $lines[] = $indent.'username: '.$var('USERNAME');
                $lines[] = $indent.'password: '.$var('PASSWORD');
            }
            if (null !== $connector->scope) {
                $lines[] = $indent.'scope: '.Yaml::dump($connector->scope);
            }
            if ('basic' === $connector->clientAuth) {
                $lines[] = $indent.'client_auth: basic';
            }
        }

        return implode("\n", array_map(static fn (string $line, int $i): string => (0 === $i ? $indent : $indent.$indent).$line, $lines, array_keys($lines)))."\n";
    }

    /**
     * The environment variables that environmentEntry() reads, with an example value ('' for secrets).
     *
     * @return array<string, string>
     */
    public function variables(Connector $connector): array
    {
        $prefix = $connector->variablePrefix().'_';
        $variables = [$prefix.'URL' => match ($connector->type) {
            ConnectorType::Dbal => \sprintf('postgresql://user:password@127.0.0.1:5432/%s?serverVersion=16&charset=utf8', $connector->app),
            ConnectorType::Rest => \sprintf('https://%s.example.com/api', $connector->app),
            ConnectorType::GraphQl => \sprintf('https://%s.example.com/graphql', $connector->app),
        }];
        $auth = $connector->auth;
        if (AuthType::Bearer === $auth) {
            $variables[$prefix.'TOKEN'] = '';
        } elseif (AuthType::ApiKey === $auth) {
            $variables[$prefix.'KEY'] = '';
        } elseif ($auth->usesTokenEndpoint()) {
            if ($connector->issuer) {
                $variables[$prefix.'ISSUER'] = 'https://sso.example.com/oauth2/default';
            } else {
                $variables[$prefix.'TOKEN_ENDPOINT'] = 'https://sso.example.com/oauth/token';
            }
            $variables[$prefix.'CLIENT_ID'] = 'multi-faker';
            $variables[$prefix.'CLIENT_SECRET'] = '';
            if (AuthType::Password === $auth) {
                $variables[$prefix.'USERNAME'] = '';
                $variables[$prefix.'PASSWORD'] = '';
            }
        }

        return $variables;
    }

    /**
     * Adds the connection to the YAML of an environment, keeping its comments and layout.
     *
     * @return string|null the new YAML, or null when the file cannot be changed safely (for example a
     *                     "connections" map written inline); the caller then shows environmentEntry()
     *
     * @throws ParseException
     */
    public function addToEnvironment(string $yaml, Connector $connector): ?string
    {
        $before = Yaml::parse($yaml) ?? [];
        if (!\is_array($before)) {
            return null;
        }

        $lines = explode("\n", $yaml);
        $header = array_find_key($lines, static fn ($line): bool => str_starts_with($line, 'connections:'));

        if (null === $header) {
            $new = rtrim($yaml)."\n\nconnections:\n".$this->environmentEntry($connector);
        } elseif (1 === preg_match('/^connections:\s*(\{\s*\}|~|null)?\s*(#.*)?$/', $lines[$header], $m)) {
            if ('' !== ($m[1] ?? '')) {
                $lines[$header] = 'connections:'.(isset($m[2]) ? ' '.$m[2] : '');
            }
            $indent = null;
            $end = \count($lines);
            for ($i = $header + 1, $n = \count($lines); $i < $n; ++$i) {
                if (1 === preg_match('/^[^\s#]/', $lines[$i])) {
                    $end = $i;
                    break;
                }
                if (null === $indent && 1 === preg_match('/^( +)[^\s#]/', $lines[$i], $found)) {
                    $indent = $found[1];
                }
            }
            // Blank lines and comments just before the next key belong to that key.
            while ($end > $header + 1 && ('' === trim($lines[$end - 1]) || str_starts_with($lines[$end - 1], '#'))) {
                --$end;
            }
            array_splice($lines, $end, 0, explode("\n", rtrim($this->environmentEntry($connector, $indent ?? '  '), "\n")));
            $new = implode("\n", $lines);
        } else {
            return null;
        }

        $expected = $before;
        $connections = $before['connections'] ?? [];
        if (!\is_array($connections)) {
            return null;
        }
        $entry = Yaml::parse("connections:\n".$this->environmentEntry($connector));
        $connections[$connector->id()] = \is_array($entry) && \is_array($entry['connections'] ?? null) ? $entry['connections'][$connector->id()] ?? null : null;
        $expected['connections'] = $connections;

        try {
            return Yaml::parse($new) === $expected ? $new : null;
        } catch (ParseException) {
            return null;
        }
    }

    private function dbalEntity(Connector $connector, string $entity): string
    {
        return <<<YAML
              {$entity}:
                connection: {$connector->connection}
                table: {$entity}
                # A field that identifies an existing row, needed by --mode=skip_existing and upsert:
                # natural_key: [email]
                # Fixture field => column, when the names differ:
                # columns: { firstName: first_name }

            YAML;
    }

    private function restEntity(Connector $connector, string $entity): string
    {
        return <<<YAML
              {$entity}:
                connection: {$connector->connection}
                endpoint: /{$entity}   # POST <base_uri>/{$entity} with the fixture as JSON
                # Where the new id is in the response (default: \$.id):
                # identifier_path: '\$.id'
                # A field that identifies an existing record, and how to find it, needed by --mode=skip_existing and upsert:
                # natural_key: [code]
                # lookup: { endpoint: '/{$entity}?code={code}', items_path: '\$[*]' }
                # Needed by mf:teardown:
                # delete: { endpoint: '/{$entity}/{id}' }

            YAML;
    }

    private function graphQlEntity(Connector $connector, string $entity): string
    {
        $type = str_replace('_', '', ucwords($entity, '_'));

        return <<<YAML
              {$entity}:
                connection: {$connector->connection}
                mutation: 'mutation(\$input: Create{$type}Input!) { create{$type}(input: \$input) { id } }'
                result_path: '\$.data.create{$type}'
                # A field that identifies an existing record, and how to find it, needed by --mode=skip_existing and upsert:
                # natural_key: [code]
                # lookup: { query: 'query(\$code: String!) { {$entity}(code: \$code) { id } }', result_path: '\$.data.{$entity}' }
                # Needed by mf:teardown:
                # delete: { mutation: 'mutation(\$id: ID!) { delete{$type}(id: \$id) { id } }' }

            YAML;
    }
}
