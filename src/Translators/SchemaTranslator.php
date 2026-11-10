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
 *    /{index}/_mapping` (update), first bringing the index's analysis settings up to
 *    date when they differ. Emits `{"acknowledged": true}` — the shape
 *    {@see \Silverstripe\Search\Client\Model\SchemaPostResponse} deserialises and
 *    that `BifrostService::configure()` asserts via `getAcknowledged()`.
 *  - `GET /{engine}/schema` -> `GET /{index}/_mapping`, flattened to the
 *    `{field: type}` shape {@see \Silverstripe\Search\Client\Model\Schema} accepts.
 */
class SchemaTranslator implements EndpointTranslator
{

    private const string KEY_MAPPINGS = 'mappings';

    private const string KEY_ACKNOWLEDGED = 'acknowledged';

    private const string KEY_SETTINGS = 'settings';

    private const string KEY_ANALYSIS = 'analysis';

    private const string ANALYSIS_SETTING_PREFIX = 'index.analysis.';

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
            $this->updateAnalysis($index, $definition[self::KEY_SETTINGS][self::KEY_ANALYSIS] ?? []);
            $this->client->send('PUT', $index . '/_mapping', $definition[self::KEY_MAPPINGS]);
        } else {
            $this->client->send('PUT', $index, $definition);
        }

        return $this->responseFactory->json([self::KEY_ACKNOWLEDGED => true]);
    }

    /**
     * Bring an existing index's analysis settings in line with the definition, leaving it
     * untouched when they already match.
     *
     * Documents already in the index keep the tokens they were stored with until they are reindexed.
     *
     * @param string $index - the Elasticsearch index name
     * @param array<string, mixed> $analysis - the `analysis` settings the index should have
     */
    private function updateAnalysis(string $index, array $analysis): void
    {
        if (!$analysis || $this->hasAnalysis($index, $analysis)) {
            return;
        }

        // ES rejects analysis changes on an open index.
        $this->client->send('POST', $index . '/_close');

        try {
            $this->client->send('PUT', $index . '/_settings', [self::KEY_ANALYSIS => $analysis]);
        } finally {
            $this->client->send('POST', $index . '/_open?wait_for_active_shards=1');
        }
    }

    /**
     * Check whether an index already has every analysis setting in the definition.
     *
     * Settings on the index that the definition does not name are ignored, since ES cannot remove
     * them without recreating the index.
     *
     * @param string $index - the Elasticsearch index name
     * @param array<string, mixed> $analysis - the `analysis` settings the index should have
     * @return bool - true when no setting in the definition is missing or different
     */
    private function hasAnalysis(string $index, array $analysis): bool
    {
        $response = $this->client->send('GET', $index . '/_settings/index.analysis.*?flat_settings=true');
        $indexSettings = reset($response);
        $current = is_array($indexSettings) ? ($indexSettings[self::KEY_SETTINGS] ?? []) : [];

        foreach ($this->flattenSettings($analysis, self::ANALYSIS_SETTING_PREFIX) as $key => $value) {
            if (($current[$key] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Flatten nested settings into the dotted keys and string values ES returns with `flat_settings`.
     *
     * @param array<string, mixed> $settings - the nested settings
     * @param string $prefix - the dotted path the settings sit under
     * @return array<string, string|list<string>> - the settings keyed by their full dotted path
     */
    private function flattenSettings(array $settings, string $prefix): array
    {
        $flat = [];

        foreach ($settings as $key => $value) {
            $path = $prefix . $key;

            if (is_array($value) && !array_is_list($value)) {
                $flat += $this->flattenSettings($value, $path . '.');

                continue;
            }

            $flat[$path] = is_array($value)
                ? array_map($this->settingString(...), $value)
                : $this->settingString($value);
        }

        return $flat;
    }

    /**
     * Render a setting value the way ES returns it in a settings response.
     *
     * @param mixed $value - a scalar setting value
     * @return string - the value as ES reports it
     */
    private function settingString(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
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
