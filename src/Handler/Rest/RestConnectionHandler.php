<?php

declare(strict_types=1);

namespace App\Handler\Rest;

use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use App\Core\Config\WriteMode;
use App\Core\Exception\HandlerException;
use App\Core\Handler\ConnectionHandlerInterface;
use App\Core\Handler\WriteItem;
use App\Core\Util\Arrays;
use App\Handler\Rest\Auth\Authenticator;
use Symfony\Component\JsonPath\JsonCrawler;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends one request per fixture, "concurrency" requests at a time.
 *
 * The fixture field "_as" (never sent) selects the user to impersonate with token_exchange auth.
 */
final readonly class RestConnectionHandler implements ConnectionHandlerInterface
{
    public const string IMPERSONATE_FIELD = '_as';

    public function __construct(
        private HttpClientInterface $client,
        private Authenticator $authenticator,
        private string $baseUri,
        private int $concurrency,
    ) {
    }

    public function targetHosts(): array
    {
        $host = parse_url($this->baseUri, \PHP_URL_HOST);

        return array_values(array_unique([...(\is_string($host) ? [$host] : []), ...$this->authenticator->hosts()]));
    }

    public function begin(): void
    {
    }

    public function commit(): void
    {
    }

    public function rollBack(): void
    {
    }

    public function truncate(EntityMapping $entity, StepMapping $step): void
    {
        // APIs cannot be emptied generically: use upsert or skip_existing to re-run safely.
    }

    public function write(EntityMapping $entity, StepMapping $step, WriteMode $mode, array $items): array
    {
        $needsId = [] !== array_filter($items, static fn (WriteItem $i): bool => null === ($i->record[$entity->identifier] ?? null));
        $captures = $this->captures(CaptureMap::forCreate($entity, $step->options, $needsId));

        if (WriteMode::Insert === $mode) {
            return $this->create($step, $items, $captures);
        }

        $lookup = $this->array($step->options['lookup'] ?? null) ?? throw new HandlerException(\sprintf('Entity "%s": mode "%s" needs a "lookup" on its REST step.', $entity->id(), $mode->value));
        $update = WriteMode::Upsert === $mode
            ? $this->array($step->options['update'] ?? null) ?? throw new HandlerException(\sprintf('Entity "%s": mode "upsert" needs an "update" on its REST step.', $entity->id())) : null;

        $found = $this->lookup($entity, $items, $lookup);
        $lookupCaptures = $this->captures(CaptureMap::forLookup($entity, $step->options, $needsId));

        $results = [];
        $missing = [];
        $updates = [];
        foreach ($items as $i => $item) {
            if (null === $found[$i]) {
                $missing[$i] = $item;
                continue;
            }
            $results[$i] = [...$this->read($lookupCaptures, [], $found[$i], $item), self::EXISTED => true];
            if (null !== $update) {
                $updates[$i] = new WriteItem($item->fixtureId, $item->payload, [...$item->record, ...array_diff_key($results[$i], [self::EXISTED => true])]);
            }
        }

        if (null !== $update && [] !== $updates) {
            $this->send(array_map(fn (WriteItem $item): array => $this->request($this->string($update['method'] ?? 'PUT'), $this->string($update['endpoint']), $step, $item), $updates));
        }

        if ([] !== $missing) {
            $created = $this->create($step, array_values($missing), $captures);
            foreach (array_keys($missing) as $n => $i) {
                $results[$i] = $created[$n];
            }
        }

        ksort($results);

        return array_values($results);
    }

    public function find(EntityMapping $entity, StepMapping $step, array $criteria): ?array
    {
        $lookup = Arrays::nullableStringKeyed($step->options['lookup'] ?? null)
            ?? throw new HandlerException(\sprintf('Entity "%s": lookups need a "lookup" on its REST step.', $entity->id()));

        $item = new WriteItem($entity->id().json_encode($criteria), $criteria, $criteria);
        $response = $this->send([[
            'method' => 'GET',
            'url' => $this->render($this->string($lookup['endpoint'] ?? ''), $item),
            'options' => [],
            'subject' => null,
            'fixture' => $item->fixtureId,
            'accept' => [200, 404],
        ]])[0];

        if (404 === $response['status'] || '' === trim($response['body'])) {
            return null;
        }

        $matches = [];
        foreach (new JsonCrawler($response['body'])->find($this->string($lookup['items_path'] ?? '$[*]')) as $candidate) {
            if (\is_array($candidate) && $this->matchesCriteria($criteria, $candidate)) {
                $matches[] = $candidate;
            }
        }
        if (\count($matches) > 1) {
            throw new HandlerException(\sprintf('Lookup of "%s" matches several resources for %s; add criteria.', $entity->id(), json_encode($criteria)));
        }
        if ([] === $matches) {
            return null;
        }

        $json = json_encode($matches[0], \JSON_THROW_ON_ERROR);

        return [...Arrays::stringKeyed($matches[0]), ...$this->read($this->captures(CaptureMap::forLookup($entity, $step->options, true)), [], $json, $item)];
    }

    /**
     * @param array<string, mixed> $criteria
     * @param array<mixed>         $candidate
     */
    private function matchesCriteria(array $criteria, array $candidate): bool
    {
        foreach ($criteria as $field => $expected) {
            $actual = $candidate[$field] ?? null;
            if (!\is_scalar($expected) || !\is_scalar($actual) || strtolower((string) $expected) !== strtolower((string) $actual)) {
                return false;
            }
        }

        return true;
    }

    public function update(EntityMapping $entity, StepMapping $step, array $items): void
    {
        $patch = Arrays::nullableStringKeyed($step->options['patch'] ?? null)
            ?? Arrays::nullableStringKeyed($step->options['update'] ?? null)
            ?? throw new HandlerException(\sprintf('Entity "%s": deferred fields need a "patch" (or "update") on its REST step.', $entity->id()));

        $this->send(array_map(fn (WriteItem $item): array => $this->request($this->string($patch['method'] ?? 'PATCH'), $this->string($patch['endpoint'] ?? ''), $step, $item), $items));
    }

    public function delete(EntityMapping $entity, StepMapping $step, array $items): void
    {
        $delete = Arrays::nullableStringKeyed($step->options['delete'] ?? null)
            ?? throw new HandlerException(\sprintf('Entity "%s": teardown needs a "delete" on its REST step, e.g. {endpoint: /things/{%s}}.', $entity->id(), $entity->identifier));

        $this->send(array_map(fn (WriteItem $item): array => [
            'method' => $this->string($delete['method'] ?? 'DELETE'),
            'url' => $this->render($this->string($delete['endpoint'] ?? ''), $item),
            'options' => [],
            'subject' => $this->subject($item),
            'fixture' => $item->fixtureId,
            'accept' => [200, 202, 204, 404],
        ], $items));
    }

    public function close(): void
    {
    }

    /**
     * @param list<WriteItem>        $items
     * @param array<string, Capture> $captures
     *
     * @return list<array<string, mixed>>
     */
    private function create(StepMapping $step, array $items, array $captures): array
    {
        $method = $this->string($step->options['method'] ?? 'POST');
        $endpoint = $this->string($step->options['endpoint'] ?? '');
        $responses = $this->send(array_map(fn (WriteItem $item): array => $this->request($method, $endpoint, $step, $item), $items));

        $results = [];
        foreach ($items as $i => $item) {
            $results[] = $this->read($captures, $responses[$i]['headers'], $responses[$i]['body'], $item);
        }

        return $results;
    }

    /**
     * Finds existing resources by natural key.
     *
     * @param list<WriteItem>      $items
     * @param array<string, mixed> $lookup
     *
     * @return list<string|null> JSON of the matching resource per item
     */
    private function lookup(EntityMapping $entity, array $items, array $lookup): array
    {
        $endpoint = $this->string($lookup['endpoint']);
        $responses = $this->send(array_map(fn (WriteItem $item): array => [
            'method' => 'GET',
            'url' => $this->render($endpoint, $item),
            'options' => [],
            'subject' => $this->subject($item),
            'fixture' => $item->fixtureId,
            'accept' => [200, 404],
        ], $items));

        $found = [];
        foreach ($items as $i => $item) {
            $found[] = $this->match($entity, $item, $responses[$i], $this->string($lookup['items_path'] ?? '$[*]'));
        }

        return $found;
    }

    /**
     * @param array{status: int, headers: array<string, list<string>>, body: string} $response
     */
    private function match(EntityMapping $entity, WriteItem $item, array $response, string $itemsPath): ?string
    {
        if (404 === $response['status'] || '' === trim($response['body'])) {
            return null;
        }

        foreach (new JsonCrawler($response['body'])->find($itemsPath) as $candidate) {
            if (\is_array($candidate) && $this->matches($entity, $item, $candidate)) {
                return json_encode($candidate, \JSON_THROW_ON_ERROR);
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $candidate
     */
    private function matches(EntityMapping $entity, WriteItem $item, array $candidate): bool
    {
        foreach ($entity->naturalKey as $field) {
            $expected = $item->payload[$field] ?? $item->record[$field] ?? null;
            $actual = $candidate[$field] ?? null;
            if (!\is_scalar($expected) || !\is_scalar($actual) || strtolower((string) $expected) !== strtolower((string) $actual)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{method: string, url: string, options: array<string, mixed>, subject: string|null, fixture: string, accept: list<int>|null}
     */
    private function request(string $method, string $endpoint, StepMapping $step, WriteItem $item): array
    {
        $payload = self::normalize($item->payload);
        $envelope = $step->options['envelope'] ?? null;
        $headers = Arrays::stringMap($step->options['headers'] ?? null) ?? [];
        $accept = Arrays::nullableIntList($step->options['expected_status'] ?? null);

        return [
            'method' => $method,
            'url' => $this->render($endpoint, $item),
            'options' => ['json' => \is_string($envelope) ? [$envelope => $payload] : $payload, 'headers' => $headers],
            'subject' => $this->subject($item),
            'fixture' => $item->fixtureId,
            'accept' => $accept,
        ];
    }

    /**
     * Sends requests "concurrency" at a time; retries once with fresh credentials on 401.
     *
     * @param array<int, array{method: string, url: string, options: array<string, mixed>, subject: string|null, fixture: string, accept: list<int>|null}> $requests
     *
     * @return array<int, array{status: int, headers: array<string, list<string>>, body: string}>
     */
    private function send(array $requests): array
    {
        $results = [];
        foreach (array_chunk($requests, max(1, $this->concurrency), true) as $chunk) {
            for ($attempt = 1; $attempt <= 2 && [] !== $chunk; ++$attempt) {
                $responses = [];
                foreach ($chunk as $i => $request) {
                    // An absolute URL would replace base_uri, and its host is not checked against allowed_hosts.
                    if (1 === preg_match('#^([A-Za-z][A-Za-z0-9+.\-]*:|//)#', $request['url'])) {
                        throw new HandlerException(\sprintf('%s: endpoint "%s" must be a path under base_uri.', $request['fixture'], $request['url']));
                    }
                    $options = $request['options'];
                    $options['headers'] = (Arrays::stringMap($options['headers'] ?? null) ?? []) + $this->authenticator->headers($request['subject']);
                    $responses[$i] = $this->client->request($request['method'], ltrim($request['url'], '/'), $options);
                }

                $retry = [];
                $error = null;
                // Every response is read before failing: an unread error response throws the HTTP
                // client's own exception when it is destroyed, which would hide this one.
                foreach ($responses as $i => $response) {
                    try {
                        $status = $response->getStatusCode();
                        $body = $response->getContent(false);
                    } catch (TransportExceptionInterface $e) {
                        $error ??= new HandlerException(\sprintf('%s: %s %s failed: %s', $chunk[$i]['fixture'], $chunk[$i]['method'], $chunk[$i]['url'], $e->getMessage()), previous: $e);
                        continue;
                    }
                    if (401 === $status && 1 === $attempt) {
                        $retry[$i] = $chunk[$i];
                        continue;
                    }
                    $accept = $chunk[$i]['accept'];
                    if (null === $accept ? ($status < 200 || $status >= 300) : !\in_array($status, $accept, true)) {
                        $error ??= new HandlerException(\sprintf('%s: %s %s returned HTTP %d: %s', $chunk[$i]['fixture'], $chunk[$i]['method'], $chunk[$i]['url'], $status, mb_substr($body, 0, 500)));
                        continue;
                    }
                    $results[$i] = ['status' => $status, 'headers' => $response->getHeaders(false), 'body' => $body];
                }
                if ($error instanceof HandlerException) {
                    throw $error;
                }

                if ([] !== $retry) {
                    $this->authenticator->invalidate();
                }
                $chunk = $retry;
            }
        }

        return $results;
    }

    /**
     * @param array<string, Capture>      $captures
     * @param array<string, list<string>> $headers
     *
     * @return array<string, mixed>
     */
    private function read(array $captures, array $headers, string $body, WriteItem $item): array
    {
        $result = [];
        foreach ($captures as $field => $capture) {
            try {
                $result[$field] = $capture->read($headers, $body);
            } catch (HandlerException $e) {
                throw new HandlerException(\sprintf('%s: %s', $item->fixtureId, $e->getMessage()), previous: $e);
            }
        }

        return $result;
    }

    /**
     * Replaces "{field}" with URL-encoded record values.
     */
    private function render(string $endpoint, WriteItem $item): string
    {
        return (string) preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_\-]*)\}/', static function (array $m) use ($item): string {
            $value = $item->record[$m[1]] ?? throw new HandlerException(\sprintf('%s: endpoint placeholder "{%s}" has no value.', $item->fixtureId, $m[1]));

            return rawurlencode(\is_scalar($value) || $value instanceof \Stringable ? (string) $value : '');
        }, $endpoint);
    }

    private function subject(WriteItem $item): ?string
    {
        $subject = $item->record[self::IMPERSONATE_FIELD] ?? null;

        return \is_scalar($subject) ? (string) $subject : null;
    }

    /**
     * @param array<string, string> $specs
     *
     * @return array<string, Capture>
     */
    private function captures(array $specs): array
    {
        return array_map(Capture::parse(...), $specs);
    }

    private static function normalize(mixed $value): mixed
    {
        return match (true) {
            \is_array($value) => array_map(self::normalize(...), $value),
            $value instanceof \DateTimeInterface => $value->format(\DATE_ATOM),
            $value instanceof \BackedEnum => $value->value,
            default => $value,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function array(mixed $value): ?array
    {
        return Arrays::nullableStringKeyed($value);
    }

    private function string(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
