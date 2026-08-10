<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Translators;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;
use SilverStripe\SearchLocalElastic\Operation;
use SilverStripe\SearchLocalElastic\Support\IndexNaming;

/**
 * Translates the Bifröst settings endpoints to Elasticsearch `_settings` calls.
 *
 *  - `GET  /{engine}/settings` -> `GET /{index}/_settings`
 *  - `POST /{engine}/settings` -> `PUT /{index}/_settings`
 *
 * Bifröst's {@see \Silverstripe\Search\Client\Model\SettingsResponse} only models a
 * `precision` integer (App-Search relevance tuning) which has no Elasticsearch
 * equivalent. The site never exercises settings (see PLAN §7), so this is kept
 * minimal-but-valid: the ES call is issued for parity, but the emitted body is a
 * stable default `precision` that deserialises cleanly into the SDK model.
 */
class SettingsTranslator implements EndpointTranslator
{

    /**
     * Bifröst's documented default precision (see SettingsPost docblock: "2:
     * Default").
     */
    private const int DEFAULT_PRECISION = 2;

    public function __construct(
        private readonly PsrResponseFactory $responseFactory,
        private readonly ElasticClient $client,
    ) {
    }

    public function supports(RequestRoute $route): bool
    {
        return in_array($route->getOperation(), [Operation::SettingsGet, Operation::SettingsUpdate], true);
    }

    public function translate(RequestRoute $route, RequestInterface $request): ResponseInterface
    {
        $index = IndexNaming::toIndex((string) $route->getEngine());

        if ($route->getOperation() === Operation::SettingsUpdate) {
            $this->client->send('PUT', $index . '/_settings', $this->decodePayload($request));
        } else {
            $this->client->send('GET', $index . '/_settings');
        }

        return $this->responseFactory->json(['precision' => self::DEFAULT_PRECISION]);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(RequestInterface $request): array
    {
        $stream = $request->getBody();

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $raw = (string) $stream;

        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

}
