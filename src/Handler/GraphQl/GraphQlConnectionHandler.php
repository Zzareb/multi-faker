<?php

declare(strict_types=1);

namespace App\Handler\GraphQl;

use App\Core\Config\EntityMapping;
use App\Core\Config\StepMapping;
use App\Core\Config\WriteMode;
use App\Core\Exception\HandlerException;
use App\Core\Handler\ConnectionHandlerInterface;
use App\Core\Handler\WriteItem;
use App\Core\Util\Arrays;
use App\Handler\Rest\Auth\Authenticator;
use App\Handler\Rest\Capture;
use App\Handler\Rest\CaptureMap;
use Symfony\Component\JsonPath\Exception\ExceptionInterface as JsonPathException;
use Symfony\Component\JsonPath\JsonCrawler;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * One GraphQL operation per fixture, "concurrency" operations at a time. A response with "errors"
 * fails the run, even with HTTP 200.
 */
final readonly class GraphQlConnectionHandler implements ConnectionHandlerInterface
{
    public function __construct(
        private HttpClientInterface $client,
        private Authenticator $authenticator,
        private string $endpoint,
        private int $concurrency,
    ) {
    }

    public function targetHosts(): array
    {
        $host = parse_url($this->endpoint, \PHP_URL_HOST);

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
        // A GraphQL API cannot be emptied generically: use upsert or skip_existing to re-run safely.
    }

    public function write(EntityMapping $entity, StepMapping $step, WriteMode $mode, array $items): array
    {
        $needsId = [] !== array_filter($items, static fn (WriteItem $i): bool => null === ($i->record[$entity->identifier] ?? null));
        $captures = $this->captures(CaptureMap::forCreate($entity, $step->options, $needsId));

        $results = [];
        $missing = $items;
        if (WriteMode::Insert !== $mode) {
            $found = $this->lookup($entity, $step, array_map(static fn (WriteItem $item): array => array_intersect_key($item->record, array_flip($entity->naturalKey)), $items), $items);
            $lookupCaptures = $this->captures(CaptureMap::forLookup($entity, $step->options, $needsId));
            $updates = [];
            $missing = [];
            foreach ($items as $i => $item) {
                if (null === $found[$i]) {
                    $missing[$i] = $item;
                    continue;
                }
                $results[$i] = [...$this->read($lookupCaptures, $found[$i], $item), self::EXISTED => true];
                $updates[$i] = new WriteItem($item->fixtureId, $item->payload, [...$item->record, ...array_diff_key($results[$i], [self::EXISTED => true])]);
            }
            if (WriteMode::Upsert === $mode && [] !== $updates) {
                $this->update($entity, $step, array_values($updates));
            }
        }

        if ([] !== $missing) {
            $input = $step->options['input'] ?? null;
            $responses = $this->execute($this->string($step->options['mutation']), array_map(
                static fn (WriteItem $item): array => \is_string($input) ? [$input => $item->payload] : $item->payload,
                $missing,
            ), $missing);
            foreach ($responses as $i => $data) {
                $result = $this->first($data, $this->string($step->options['result_path'] ?? '$.data.*'), $missing[$i]);
                $results[$i] = $this->read($captures, $result, $missing[$i]);
            }
        }

        ksort($results);

        return array_values($results);
    }

    public function find(EntityMapping $entity, StepMapping $step, array $criteria): ?array
    {
        $item = new WriteItem($entity->id().json_encode($criteria), $criteria, $criteria);
        $found = $this->lookup($entity, $step, [$criteria], [$item])[0];
        if (null === $found) {
            return null;
        }

        $record = json_decode($found, true, flags: \JSON_THROW_ON_ERROR);

        return [...(\is_array($record) ? Arrays::stringKeyed($record) : []), ...$this->read($this->captures(CaptureMap::forLookup($entity, $step->options, true)), $found, $item)];
    }

    public function update(EntityMapping $entity, StepMapping $step, array $items): void
    {
        $update = Arrays::nullableStringKeyed($step->options['update'] ?? null)
            ?? throw new HandlerException(\sprintf('Entity "%s": upsert and deferred fields need an "update" mutation on its GraphQL step.', $entity->id()));
        $input = $update['input'] ?? null;

        $this->execute($this->string($update['mutation'] ?? ''), array_map(
            fn (WriteItem $item): array => [$entity->identifier => $this->identifier($entity, $item), ...(\is_string($input) ? [$input => $item->payload] : $item->payload)],
            $items,
        ), $items);
    }

    public function delete(EntityMapping $entity, StepMapping $step, array $items): void
    {
        $delete = Arrays::nullableStringKeyed($step->options['delete'] ?? null)
            ?? throw new HandlerException(\sprintf('Entity "%s": teardown needs a "delete" mutation on its GraphQL step.', $entity->id()));

        $this->execute($this->string($delete['mutation'] ?? ''), array_map(
            fn (WriteItem $item): array => [$entity->identifier => $this->identifier($entity, $item)],
            $items,
        ), $items);
    }

    public function close(): void
    {
    }

    /**
     * @param list<array<string, mixed>> $variables one set per item
     * @param array<int, WriteItem>      $items
     *
     * @return array<int, string|null> JSON of the found object per item, null when not found
     */
    private function lookup(EntityMapping $entity, StepMapping $step, array $variables, array $items): array
    {
        $lookup = Arrays::nullableStringKeyed($step->options['lookup'] ?? null)
            ?? throw new HandlerException(\sprintf('Entity "%s": this mode or lookup needs a "lookup" query on its GraphQL step.', $entity->id()));
        $path = $this->string($lookup['result_path'] ?? '$.data.*');

        $found = [];
        foreach ($this->execute($this->string($lookup['query'] ?? ''), $variables, array_values($items)) as $i => $data) {
            $matches = new JsonCrawler($data)->find($path);
            $match = $matches[0] ?? null;
            if (\is_array($match) && array_is_list($match)) {
                if (\count($match) > 1) {
                    throw new HandlerException(\sprintf('%s: the lookup of "%s" matches %d objects; add criteria.', $items[$i]->fixtureId, $entity->id(), \count($match)));
                }
                $match = $match[0] ?? null;
            }
            $found[$i] = \is_array($match) ? json_encode($match, \JSON_THROW_ON_ERROR) : null;
        }

        return $found;
    }

    /**
     * Sends the operation once per variable set.
     *
     * @param array<int, array<string, mixed>> $variables
     * @param array<int, WriteItem>            $items     same keys
     *
     * @return array<int, string> response bodies, same keys
     */
    private function execute(string $document, array $variables, array $items): array
    {
        $results = [];
        foreach (array_chunk($variables, max(1, $this->concurrency), true) as $chunk) {
            for ($attempt = 1; $attempt <= 2 && [] !== $chunk; ++$attempt) {
                $responses = [];
                foreach ($chunk as $i => $vars) {
                    $subject = $items[$i]->record['_as'] ?? null;
                    $responses[$i] = $this->client->request('POST', $this->endpoint, [
                        'json' => ['query' => $document, 'variables' => self::serializable($vars)],
                        'headers' => $this->authenticator->headers(\is_string($subject) ? $subject : null),
                    ]);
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
                        $error ??= new HandlerException(\sprintf('%s: GraphQL request failed: %s', $items[$i]->fixtureId, $e->getMessage()), previous: $e);
                        continue;
                    }
                    if (401 === $status && 1 === $attempt) {
                        $retry[$i] = $chunk[$i];
                        continue;
                    }
                    if ($status < 200 || $status >= 300) {
                        $error ??= new HandlerException(\sprintf('%s: GraphQL endpoint returned HTTP %d: %s', $items[$i]->fixtureId, $status, mb_substr($body, 0, 500)));
                        continue;
                    }
                    try {
                        $errors = new JsonCrawler($body)->find('$.errors[*].message');
                    } catch (JsonPathException $e) {
                        $error ??= new HandlerException(\sprintf('%s: GraphQL endpoint returned an invalid answer: %s', $items[$i]->fixtureId, mb_substr($body, 0, 500)), previous: $e);
                        continue;
                    }
                    if ([] !== $errors) {
                        $error ??= new HandlerException(\sprintf('%s: GraphQL errors: %s', $items[$i]->fixtureId, implode('; ', array_map(static fn (mixed $m): string => \is_scalar($m) ? (string) $m : 'unknown error', $errors))));
                        continue;
                    }
                    $results[$i] = $body;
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

    private function first(string $body, string $path, WriteItem $item): string
    {
        $matches = new JsonCrawler($body)->find($path);
        if ([] === $matches || !\is_array($matches[0])) {
            throw new HandlerException(\sprintf('%s: "%s" matched no object in: %s', $item->fixtureId, $path, mb_substr($body, 0, 300)));
        }

        return json_encode($matches[0], \JSON_THROW_ON_ERROR);
    }

    private function identifier(EntityMapping $entity, WriteItem $item): mixed
    {
        return $item->record[$entity->identifier] ?? throw new HandlerException(\sprintf('%s: no "%s" to locate the object.', $item->fixtureId, $entity->identifier));
    }

    /**
     * @param array<string, Capture> $captures
     *
     * @return array<string, mixed>
     */
    private function read(array $captures, string $json, WriteItem $item): array
    {
        $result = [];
        foreach ($captures as $field => $capture) {
            try {
                $result[$field] = $capture->read([], $json);
            } catch (HandlerException $e) {
                throw new HandlerException(\sprintf('%s: %s', $item->fixtureId, $e->getMessage()), previous: $e);
            }
        }

        return $result;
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

    private function string(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }

    private static function serializable(mixed $value): mixed
    {
        return match (true) {
            \is_array($value) => array_map(self::serializable(...), $value),
            $value instanceof \DateTimeInterface => $value->format(\DATE_ATOM),
            $value instanceof \BackedEnum => $value->value,
            default => $value,
        };
    }
}
