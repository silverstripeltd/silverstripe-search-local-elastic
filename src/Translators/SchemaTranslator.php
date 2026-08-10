<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Translators;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;
use SilverStripe\SearchLocalElastic\Operation;
use SilverStripe\SearchLocalElastic\Support\IndexNaming;
use SilverStripe\SearchLocalElastic\Support\SchemaMapper;

/**
 * Translates the Bifröst schema endpoints into Elasticsearch index/mapping calls.
 *
 *  - `POST /{engine}/schema` -> `PUT /{index}` (create with settings+mappings from
 *    the {@see SchemaMapper}) if the index is absent, otherwise `PUT
 *    /{index}/_mapping` (update). Emits `{"acknowledged": true}` — the shape
 *    {@see \Silverstripe\Search\Client\Model\SchemaPostResponse} deserialises and
 *    that `BifrostService::configure()` asserts via `getAcknowledged()`.
 *  - `GET /{engine}/schema` -> `GET /{index}/_mapping`, flattened to the
 *    `{field: type}` shape {@see \Silverstripe\Search\Client\Model\Schema} accepts.
 */
class SchemaTranslator implements EndpointTranslator
{

    private const string KEY_MAPPINGS = 'mappings';

    private const string KEY_ACKNOWLEDGED = 'acknowledged';

    public function __construct(
        private readonly PsrResponseFactory $responseFactory,
        private readonly ElasticClient $client,
        private readonly SchemaMapper $schemaMapper,
    ) {
    }

    public function supports(RequestRoute $route): bool
    {
        return in_array($route->getOperation(), [Operation::SchemaUpdate, Operation::SchemaGet], true);
    }

    public function translate(RequestRoute $route, RequestInterface $request): ResponseInterface
    {
        $engine = (string) $route->getEngine();
        $index = IndexNaming::toIndex($engine);

        if ($route->getOperation() === Operation::SchemaGet) {
            return $this->getSchema($index);
        }

        return $this->updateSchema($engine, $index);
    }

    private function updateSchema(string $engine, string $index): ResponseInterface
    {
        $suffix = $this->schemaMapper->resolveSuffix($engine);

        if ($suffix === null) {
            return $this->responseFactory->json([self::KEY_ACKNOWLEDGED => true]);
        }

        $definition = $this->schemaMapper->indexDefinition($suffix);

        if ($this->client->indexExists($index)) {
            $this->client->send('PUT', $index . '/_mapping', $definition[self::KEY_MAPPINGS]);
        } else {
            $this->client->send('PUT', $index, $definition);
        }

        return $this->responseFactory->json([self::KEY_ACKNOWLEDGED => true]);
    }

    private function getSchema(string $index): ResponseInterface
    {
        $response = $this->client->send('GET', $index . '/_mapping');

        return $this->responseFactory->json($this->flattenMapping($index, $response));
    }

    /**
     * ES returns `{<index>: {mappings: {properties: {field: {type: ...}}}}}`.
     * Bifröst's Schema model is a flat `{field: type}` object, so collapse it.
     *
     * @param array<string, mixed> $response
     * @return array<string, string>
     */
    private function flattenMapping(string $index, array $response): array
    {
        $properties = $response[$index][self::KEY_MAPPINGS]['properties'] ?? [];

        if (!is_array($properties)) {
            return [];
        }

        $schema = [];

        foreach ($properties as $field => $definition) {
            $schema[(string) $field] = (string) ($definition['type'] ?? SchemaMapper::TYPE_TEXT);
        }

        return $schema;
    }

}
