<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Client;

use GuzzleHttp\ClientInterface;
use JsonException;
use SilverStripe\SearchLocalElastic\Exception\ElasticSearchException;
use Throwable;

/**
 * Thin wrapper over a Guzzle client pointed at the local Elasticsearch server.
 *
 * It exposes only the operations the translation layer needs and normalises every
 * call into "decode the JSON body or throw {@see ElasticSearchException}", so
 * translators never deal with transport details. The underlying Guzzle client is
 * injected (with `http_errors` disabled) so tests can supply a mock handler.
 */
class ElasticClient
{

    public function __construct(private readonly ClientInterface $http)
    {
    }

    /**
     * Run a search against an index and return the decoded ES response.
     *
     * @return array<string, mixed>
     */
    public function search(string $index, array $body): array
    {
        return $this->send('POST', $index . '/_search', $body);
    }

    public function indexExists(string $index): bool
    {
        try {
            $response = $this->http->request('HEAD', ltrim($index, '/'), ['http_errors' => false]);
        } catch (Throwable $e) {
            throw new ElasticSearchException(
                sprintf('Elasticsearch HEAD %s failed: %s', $index, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        return $response->getStatusCode() === 200;
    }

    /**
     * Send a `_bulk` request. Each element of $operations is one NDJSON line
     * (e.g. an `{index: {_id: ...}}` action line, then the document line).
     *
     * @param list<array<string, mixed>> $operations
     * @return array<string, mixed>
     */
    public function bulk(string $index, array $operations): array
    {
        if (!$operations) {
            return [];
        }

        $lines = array_map(
            static fn (array $line): string => json_encode($line, JSON_THROW_ON_ERROR),
            $operations,
        );
        $ndjson = implode("\n", $lines) . "\n";

        return $this->sendRaw('POST', $index . '/_bulk', $ndjson, 'application/x-ndjson');
    }

    /**
     * Perform a JSON request against the ES server and return the decoded body.
     *
     * @param array<string, mixed>|null $json
     * @return array<string, mixed>
     */
    public function send(string $method, string $path, ?array $json = null): array
    {
        $options = ['http_errors' => false];

        if ($json !== null) {
            $options['json'] = $json;
        }

        try {
            $response = $this->http->request($method, ltrim($path, '/'), $options);
        } catch (Throwable $e) {
            throw new ElasticSearchException(
                sprintf('Elasticsearch request %s %s failed: %s', $method, $path, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();

        if ($status >= 400) {
            throw new ElasticSearchException(
                sprintf('Elasticsearch %s %s returned %d: %s', $method, $path, $status, $raw),
            );
        }

        return $this->decode($raw);
    }

    /**
     * Send a request with a raw string body and explicit content type.
     *
     * @return array<string, mixed>
     */
    private function sendRaw(string $method, string $path, string $body, string $contentType): array
    {
        try {
            $response = $this->http->request($method, ltrim($path, '/'), [
                'http_errors' => false,
                'body' => $body,
                'headers' => ['Content-Type' => $contentType],
            ]);
        } catch (Throwable $e) {
            throw new ElasticSearchException(
                sprintf('Elasticsearch request %s %s failed: %s', $method, $path, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();

        if ($status >= 400) {
            throw new ElasticSearchException(
                sprintf('Elasticsearch %s %s returned %d: %s', $method, $path, $status, $raw),
            );
        }

        return $this->decode($raw);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $raw): array
    {
        if ($raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ElasticSearchException('Elasticsearch returned invalid JSON: ' . $e->getMessage(), 0, $e);
        }

        return is_array($decoded) ? $decoded : [];
    }

}
