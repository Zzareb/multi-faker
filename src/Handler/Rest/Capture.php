<?php

declare(strict_types=1);

namespace App\Handler\Rest;

use App\Core\Exception\HandlerException;
use Symfony\Component\JsonPath\JsonCrawler;

/**
 * Reads a value from an HTTP response:
 *
 *   $.id                         JSONPath (RFC 9535) on the response body
 *   $.data.attributes.number
 *   header:Location | basename   a response header, then filters (basename, int, trim)
 */
final readonly class Capture
{
    private const array FILTERS = ['basename', 'int', 'trim'];

    /**
     * @param list<string> $filters
     */
    private function __construct(
        public string $source,
        private ?string $header,
        private ?string $jsonPath,
        private array $filters,
    ) {
    }

    public static function parse(string $spec): self
    {
        $parts = array_map(trim(...), explode('|', $spec));
        $source = array_shift($parts);
        foreach ($parts as $filter) {
            if (!\in_array($filter, self::FILTERS, true)) {
                throw new HandlerException(\sprintf('Unknown capture filter "%s" in "%s" (available: %s).', $filter, $spec, implode(', ', self::FILTERS)));
            }
        }

        if (str_starts_with($source, 'header:')) {
            return new self($spec, strtolower(trim(substr($source, 7))), null, $parts);
        }
        if (str_starts_with($source, '$')) {
            return new self($spec, null, $source, $parts);
        }

        throw new HandlerException(\sprintf('Invalid capture "%s": expected a JSONPath ("$.id") or "header:<Name>".', $spec));
    }

    public function readsHeader(): bool
    {
        return null !== $this->header;
    }

    /**
     * @param array<string, list<string>> $headers lower-cased names
     */
    public function read(array $headers, string $body): mixed
    {
        if (null !== $this->header) {
            $value = $headers[$this->header][0] ?? throw new HandlerException(\sprintf('Capture "%s": no "%s" header in the response.', $this->source, $this->header));
        } else {
            $matches = '' === trim($body) ? [] : new JsonCrawler($body)->find((string) $this->jsonPath);
            if ([] === $matches) {
                throw new HandlerException(\sprintf('Capture "%s" matched nothing in: %s', $this->source, mb_substr($body, 0, 300)));
            }
            $value = $matches[0];
        }

        foreach ($this->filters as $filter) {
            $string = \is_scalar($value) ? (string) $value : '';
            $value = match ($filter) {
                'basename' => basename(rtrim((string) parse_url($string, \PHP_URL_PATH), '/')),
                'int' => (int) $string,
                'trim' => trim($string),
                default => $value,
            };
        }

        return $value;
    }
}
