<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Translators;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\Exception\ElasticSearchException;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;
use SilverStripe\SearchLocalElastic\Operation;
use SilverStripe\SearchLocalElastic\Support\IndexNaming;
use SilverStripe\SearchLocalElastic\Support\SchemaMapper;
use SilverStripe\SearchLocalElastic\Translators\Search\BoostFunctionBuilder;

/**
 * Translates `POST /{engine}/search` into an Elasticsearch `_search` and maps the
 * ES hits back into the Bifröst search-response shape that
 * {@see \SilverStripe\DiscovererBifrost\Processors\SearchResultsProcessor} reads.
 *
 * Scope (WP0/WP3): free-text query, `all`/`any`/`none` filters (the App-Search
 * filter shape the module produces), pagination, sort, search-field weighting,
 * result-field selection and facets (value + range aggregations).
 */
class SearchTranslator implements EndpointTranslator
{

    /**
     * Local ES has no notion of Bifröst's request id, but the module's result
     * processor requires a non-empty value, so we supply a stable marker.
     */
    private const string REQUEST_ID = 'local-elasticsearch';

    private const int DEFAULT_PAGE_SIZE = 10;

    private const int DEFAULT_FACET_SIZE = 10;

    /**
     * The `id` field is Bifröst's default document identifier and the module's
     * result processor maps documents back to DataObjects through it, so we always
     * ask ES to return it even when a caller restricts `result_fields`.
     */
    private const string ID_FIELD = 'id';

    /**
     * Bifröst facet type discriminators, as produced by the module's FacetAdaptor
     * ({@see \SilverStripe\DiscovererBifrost\Query\Facet\FacetAdaptor}) and read
     * back by {@see \SilverStripe\DiscovererBifrost\Processors\SearchResultsProcessor}.
     */
    private const string FACET_TYPE_VALUE = 'value';

    private const string FACET_TYPE_RANGE = 'range';

    /**
     * ES text fields are mapped by {@see SchemaMapper} with a `.keyword` sub-field
     * so they can be aggregated on; fields the project configured as top-level
     * `keyword` (see `SchemaMapper.keyword_fields`) are aggregated on directly.
     */
    private const string KEYWORD_SUFFIX = '.keyword';

    /**
     * The `search_as_you_type` sub-fields {@see SchemaMapper} gives text fields, which a
     * `bool_prefix` query matches word prefixes against.
     */
    private const array PREFIX_SUB_FIELDS = ['.suggest', '.suggest._2gram', '.suggest._3gram'];

    // Bifröst request keys.
    private const string KEY_SEARCH_FIELDS = 'search_fields';

    private const string KEY_RESULT_FIELDS = 'result_fields';

    private const string KEY_FACETS = 'facets';

    private const string KEY_WEIGHT = 'weight';

    private const string KEY_TYPE = 'type';

    private const string KEY_BOOSTS = 'boosts';

    private const string KEY_NAME = 'name';

    private const string KEY_SIZE = 'size';

    private const string KEY_RANGES = 'ranges';

    private const string KEY_FROM = 'from';

    private const string KEY_TO = 'to';

    // ES body keys.
    private const string ES_SOURCE = '_source';

    private const string ES_FUNCTION_SCORE = 'function_score';

    private const string ES_SCORE_SUM = 'sum';

    private const string ES_AGGS = 'aggs';

    private const string ES_TERMS = 'terms';

    private const string ES_RANGE = 'range';

    private const string ES_FIELD = 'field';

    private const string ES_AGGREGATIONS = 'aggregations';

    private const string ES_BUCKETS = 'buckets';

    private const string ES_KEY = 'key';

    private const string ES_DOC_COUNT = 'doc_count';

    // Result-field entry keys (Bifröst `{raw, snippet}`), also the `result_fields` spec keys.
    private const string FIELD_RAW = 'raw';

    private const string FIELD_SNIPPET = 'snippet';

    // Default excerpt length when a snippet result field omits its size.
    private const int DEFAULT_SNIPPET_SIZE = 100;

    // ES highlight body keys — snippet result fields map to ES highlighting.
    private const string ES_HIGHLIGHT = 'highlight';

    private const string ES_FIELDS = 'fields';

    private const string ES_FRAGMENT_SIZE = 'fragment_size';

    private const string ES_NUMBER_OF_FRAGMENTS = 'number_of_fragments';

    private const string ES_NO_MATCH_SIZE = 'no_match_size';

    private const string ES_REQUIRE_FIELD_MATCH = 'require_field_match';

    /**
     * Without a schema mapper, sort and filter fields are passed to ES unchanged, and a request
     * with boosts throws.
     *
     * @param PsrResponseFactory $responseFactory - builds the Bifröst-shaped response
     * @param ElasticClient $client - the client for the local Elasticsearch
     * @param SchemaMapper|null $schemaMapper - resolves the ES field a sort, filter or boost applies to
     */
    public function __construct(
        private readonly PsrResponseFactory $responseFactory,
        private readonly ElasticClient $client,
        private readonly ?SchemaMapper $schemaMapper = null,
    ) {
    }

    public function supports(RequestRoute $route): bool
    {
        return $route->getOperation() === Operation::Search;
    }

    public function translate(RequestRoute $route, RequestInterface $request): ResponseInterface
    {
        $engine = (string) $route->getEngine();
        $payload = $this->decodePayload($request);

        $esResponse = $this->client->search(IndexNaming::toIndex($engine), $this->buildQuery($engine, $payload));

        return $this->responseFactory->json($this->mapResponse($engine, $payload, $esResponse));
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

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function buildQuery(string $engine, array $payload): array
    {
        $size = (int) ($payload['page']['size'] ?? self::DEFAULT_PAGE_SIZE);
        $current = max(1, (int) ($payload['page']['current'] ?? 1));

        $body = [
            'from' => ($current - 1) * $size,
            'size' => $size,
            'query' => ['bool' => $this->buildBool($engine, $payload)],
        ];

        $functions = $this->buildBoostFunctions($engine, (array) ($payload[self::KEY_BOOSTS] ?? []));

        if ($functions) {
            $body['query'] = [
                self::ES_FUNCTION_SCORE => [
                    'query' => $body['query'],
                    'functions' => $functions,
                    'score_mode' => self::ES_SCORE_SUM,
                    'boost_mode' => self::ES_SCORE_SUM,
                ],
            ];
        }

        $sort = $this->buildSort($engine, $payload);

        if ($sort) {
            $body['sort'] = $sort;
        }

        $source = $this->buildSource($payload);

        if ($source !== null) {
            $body[self::ES_SOURCE] = $source;
        }

        $aggs = $this->buildAggs($engine, $payload);

        if ($aggs) {
            $body[self::ES_AGGS] = $aggs;
        }

        $highlight = $this->buildHighlight($payload);

        if ($highlight) {
            $body[self::ES_HIGHLIGHT] = $highlight;
        }

        return $body;
    }

    /**
     * Map `result_fields` entries requested as a snippet (formatted) into an ES
     * `highlight` clause. `require_field_match: false` + `no_match_size` guarantee an
     * excerpt even when the match was in another field (or there was no match), which
     * mirrors Bifröst returning a snippet/teaser for the field.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function buildHighlight(array $payload): array
    {
        $resultFields = $payload[self::KEY_RESULT_FIELDS] ?? null;

        if (!is_array($resultFields)) {
            return [];
        }

        $fields = [];

        foreach ($resultFields as $field => $spec) {
            if (!is_array($spec) || !isset($spec[self::FIELD_SNIPPET])) {
                continue;
            }

            $size = (int) ($spec[self::FIELD_SNIPPET][self::KEY_SIZE] ?? self::DEFAULT_SNIPPET_SIZE);
            $fields[(string) $field] = [
                self::ES_FRAGMENT_SIZE => $size,
                self::ES_NUMBER_OF_FRAGMENTS => 1,
                self::ES_NO_MATCH_SIZE => $size,
            ];
        }

        if (!$fields) {
            return [];
        }

        return [
            self::ES_FIELDS => $fields,
            self::ES_REQUIRE_FIELD_MATCH => false,
        ];
    }

    /**
     * Translate `result_fields` into an ES `_source` include list. We always add
     * `id` so the module's result processor can map documents back to DataObjects.
     *
     * @param array<string, mixed> $payload
     * @return list<string>|null
     */
    private function buildSource(array $payload): ?array
    {
        $resultFields = $payload[self::KEY_RESULT_FIELDS] ?? null;

        if (!is_array($resultFields) || $resultFields === []) {
            return null;
        }

        $fields = array_map('strval', array_keys($resultFields));

        if (!in_array(self::ID_FIELD, $fields, true)) {
            $fields[] = self::ID_FIELD;
        }

        return array_values($fields);
    }

    /**
     * Translate the Bifröst `facets` block into ES `aggs`, keyed by field name.
     *
     * @param string $engine - the Bifröst engine name the search targets
     * @param array<string, mixed> $payload
     * @return array<string, array<string, mixed>>
     */
    private function buildAggs(string $engine, array $payload): array
    {
        $facets = $payload[self::KEY_FACETS] ?? null;

        if (!is_array($facets)) {
            return [];
        }

        $aggs = [];

        foreach ($facets as $field => $requests) {
            foreach ((array) $requests as $request) {
                $agg = $this->buildAgg($engine, (string) $field, (array) $request);

                if ($agg !== null) {
                    $aggs[(string) $field] = $agg;
                }
            }
        }

        return $aggs;
    }

    /**
     * @param string $engine - the Bifröst engine name the search targets
     * @param array<string, mixed> $request
     * @return array<string, mixed>|null
     */
    private function buildAgg(string $engine, string $field, array $request): ?array
    {
        $type = (string) ($request[self::KEY_TYPE] ?? self::FACET_TYPE_VALUE);

        if ($type === self::FACET_TYPE_RANGE) {
            return $this->buildRangeAgg($field, $request);
        }

        return $this->buildTermsAgg($engine, $field, $request);
    }

    /**
     * @param string $engine - the Bifröst engine name the search targets
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function buildTermsAgg(string $engine, string $field, array $request): array
    {
        return [
            self::ES_TERMS => [
                self::ES_FIELD => $this->aggregatableField($engine, $field),
                self::KEY_SIZE => (int) ($request[self::KEY_SIZE] ?? self::DEFAULT_FACET_SIZE),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function buildRangeAgg(string $field, array $request): array
    {
        $ranges = [];

        foreach ((array) ($request[self::KEY_RANGES] ?? []) as $range) {
            $range = (array) $range;
            $bucket = [];

            if (isset($range[self::KEY_FROM])) {
                $bucket[self::KEY_FROM] = $range[self::KEY_FROM];
            }

            if (isset($range[self::KEY_TO])) {
                $bucket[self::KEY_TO] = $range[self::KEY_TO];
            }

            if ($bucket) {
                $ranges[] = $bucket;
            }
        }

        return [
            self::ES_RANGE => [
                self::ES_FIELD => $field,
                self::KEY_RANGES => $ranges,
            ],
        ];
    }

    /**
     * The ES field a value facet on a field aggregates over: its type-appropriate field when a schema mapper
     * is available, otherwise its `.keyword` sub-field unless it is a top-level keyword field.
     */
    private function aggregatableField(string $engine, string $field): string
    {
        if ($this->schemaMapper !== null) {
            return $this->schemaMapper->aggregatableField($engine, $field);
        }

        $keywordFields = (array) SchemaMapper::config()->get('keyword_fields');

        if (in_array($field, $keywordFields, true)) {
            return $field;
        }

        return $field . self::KEYWORD_SUFFIX;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function buildBool(string $engine, array $payload): array
    {
        $bool = ['must' => [$this->buildMatch($payload)]];
        $filters = is_array($payload['filters'] ?? null) ? $payload['filters'] : [];

        return $this->addFilters($engine, $bool, $filters);
    }

    /**
     * Add a Bifröst `all`/`any`/`none` filter block to an ES bool clause. An entry that is
     * itself such a block (a nested Criteria) becomes a nested bool clause.
     *
     * @param array<string, mixed> $bool
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function addFilters(string $engine, array $bool, array $filters): array
    {
        $map = ['all' => 'filter', 'any' => 'should', 'none' => 'must_not'];

        foreach ($map as $bifrostKey => $esKey) {
            foreach (($filters[$bifrostKey] ?? []) as $entry) {
                $entry = (array) $entry;

                if ($this->isFilterGroup($entry)) {
                    $bool[$esKey][] = ['bool' => (object) $this->addFilters($engine, [], $entry)];

                    continue;
                }

                foreach ($entry as $field => $value) {
                    $bool[$esKey][] = $this->buildFilterClause($engine, (string) $field, $value);
                }
            }
        }

        if (!empty($bool['should'])) {
            $bool['minimum_should_match'] = 1;
        }

        return $bool;
    }

    /**
     * Whether a filter entry is a nested `all`/`any`/`none` block rather than a field clause.
     *
     * @param array<string, mixed> $entry
     */
    private function isFilterGroup(array $entry): bool
    {
        return $entry !== [] && array_diff(array_keys($entry), ['all', 'any', 'none']) === [];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function buildMatch(array $payload): array
    {
        $query = (string) ($payload['query'] ?? '');

        // A whitespace-only query is a browse, as Bifröst treats it, not a search for a space.
        if (trim($query) === '') {
            return ['match_all' => (object) []];
        }

        $fields = $this->buildSearchFields($payload);

        // A document scores on both clauses; the prefix clause lets "law" match "Lawyer", as Bifröst does.
        return [
            'bool' => [
                'should' => [
                    // Typo tolerance as Bifröst applies it ("nullam" also finds "nulla"). `lenient` keeps
                    // fuzziness from failing on the number and date fields a `*` field list includes.
                    ['multi_match' => [
                        'query' => $query,
                        'fields' => $fields,
                        'fuzziness' => 'AUTO',
                        'lenient' => true,
                    ]],
                    ['multi_match' => [
                        'query' => $query,
                        'type' => 'bool_prefix',
                        'fields' => $this->prefixFields($fields),
                    ]],
                ],
                'minimum_should_match' => 1,
            ],
        ];
    }

    /**
     * Build the `function_score` functions for a request's boosts.
     *
     * @param string $engine - the Bifröst engine name the search targets
     * @param array<string, mixed> $boosts - the decoded `boosts` payload, keyed by field name
     * @return list<array<string, mixed>> - the functions, empty when there are no boosts
     * @throws ElasticSearchException - when a boost is malformed, or there are boosts and no schema mapper
     */
    private function buildBoostFunctions(string $engine, array $boosts): array
    {
        if ($this->schemaMapper) {
            return (new BoostFunctionBuilder($this->schemaMapper))->build($engine, $boosts);
        }

        if (array_filter($boosts)) {
            throw new ElasticSearchException('Boosts need a schema mapper to resolve their fields.');
        }

        return [];
    }

    /**
     * The `suggest` sub-fields to prefix-match for the given search fields, keeping each field's weight.
     *
     * @param list<string> $fields - search fields, optionally suffixed with `^<weight>`
     * @return list<string> - each field's `suggest` sub-fields, carrying the field's weight
     */
    private function prefixFields(array $fields): array
    {
        $prefixFields = [];

        foreach ($fields as $field) {
            [$name, $weight] = array_pad(explode('^', $field, 2), 2, null);
            $suffix = $weight === null ? '' : '^' . $weight;

            foreach (self::PREFIX_SUB_FIELDS as $subField) {
                $prefixFields[] = $name . $subField . $suffix;
            }
        }

        return $prefixFields;
    }

    /**
     * Build the `multi_match` field list, applying `^<weight>` boosts where the
     * request supplies a weight. Defaults to all fields when no `search_fields`.
     *
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    private function buildSearchFields(array $payload): array
    {
        $searchFields = $payload[self::KEY_SEARCH_FIELDS] ?? null;

        if (!is_array($searchFields) || $searchFields === []) {
            return ['*'];
        }

        $fields = [];

        foreach ($searchFields as $field => $config) {
            $config = is_array($config) ? $config : [];
            $weight = $config[self::KEY_WEIGHT] ?? null;

            $fields[] = $weight !== null
                ? sprintf('%s^%s', (string) $field, $weight)
                : (string) $field;
        }

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildFilterClause(string $engine, string $field, mixed $value): array
    {
        if (is_array($value)) {
            // Ranges apply to number and date fields, which are not analysed, so they keep the field as given.
            if (array_key_exists('from', $value) || array_key_exists('to', $value)) {
                $range = [];

                if (isset($value['from'])) {
                    $range['gte'] = $value['from'];
                }

                if (isset($value['to'])) {
                    $range['lt'] = $value['to'];
                }

                return ['range' => [$field => $range]];
            }

            return ['terms' => [$this->exactMatchField($engine, $field) => array_values($value)]];
        }

        return ['term' => [$this->exactMatchField($engine, $field) => $value]];
    }

    /**
     * The ES field to sort or exact-match filter on, resolved through the schema mapper
     * when there is one.
     */
    private function exactMatchField(string $engine, string $field): string
    {
        return $this->schemaMapper?->exactMatchField($engine, $field) ?? $field;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array<string, string>>
     */
    private function buildSort(string $engine, array $payload): array
    {
        $sort = [];

        foreach (($payload['sort'] ?? []) as $entry) {
            foreach ((array) $entry as $field => $direction) {
                $sort[] = [$this->exactMatchField($engine, (string) $field) => strtolower((string) $direction)];
            }
        }

        return $sort;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $esResponse
     * @return array<string, mixed>
     */
    private function mapResponse(string $engine, array $payload, array $esResponse): array
    {
        $size = (int) ($payload['page']['size'] ?? self::DEFAULT_PAGE_SIZE);
        $current = max(1, (int) ($payload['page']['current'] ?? 1));

        $hits = $esResponse['hits']['hits'] ?? [];
        $total = (int) ($esResponse['hits']['total']['value'] ?? count($hits));

        $response = [
            'meta' => [
                'request_id' => self::REQUEST_ID,
                'engine' => ['name' => $engine, 'type' => 'default'],
                'page' => [
                    'current' => $current,
                    'size' => $size,
                    'total_pages' => $size > 0 ? max(1, (int) ceil($total / $size)) : 1,
                    'total_results' => $total,
                ],
            ],
            'results' => $this->mapHits($hits),
        ];

        $facets = $this->mapFacets($payload, $esResponse);

        if ($facets) {
            $response[self::KEY_FACETS] = $facets;
        }

        return $response;
    }

    /**
     * Map ES `aggregations` back into the Bifröst `facets` shape read by
     * {@see \SilverStripe\DiscovererBifrost\Processors\SearchResultsProcessor::processFacets()}:
     * `{ <field>: [ { name, type, data: [ ... ] } ] }`.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $esResponse
     * @return array<string, list<array<string, mixed>>>
     */
    private function mapFacets(array $payload, array $esResponse): array
    {
        $aggregations = $esResponse[self::ES_AGGREGATIONS] ?? null;
        $requested = $payload[self::KEY_FACETS] ?? null;

        if (!is_array($aggregations) || !is_array($requested)) {
            return [];
        }

        $facets = [];

        foreach ($requested as $field => $requests) {
            $aggregation = $aggregations[(string) $field] ?? null;

            if (!is_array($aggregation)) {
                continue;
            }

            foreach ((array) $requests as $request) {
                $facets[(string) $field][] = $this->mapFacet((array) $request, $aggregation);
            }
        }

        return $facets;
    }

    /**
     * @param array<string, mixed> $request
     * @param array<string, mixed> $aggregation
     * @return array<string, mixed>
     */
    private function mapFacet(array $request, array $aggregation): array
    {
        $type = (string) ($request[self::KEY_TYPE] ?? self::FACET_TYPE_VALUE);

        return [
            self::KEY_NAME => (string) ($request[self::KEY_NAME] ?? ''),
            self::KEY_TYPE => $type,
            'data' => $type === self::FACET_TYPE_RANGE
                ? $this->mapRangeBuckets($aggregation)
                : $this->mapValueBuckets($aggregation),
        ];
    }

    /**
     * @param array<string, mixed> $aggregation
     * @return list<array<string, mixed>>
     */
    private function mapValueBuckets(array $aggregation): array
    {
        $data = [];

        foreach ((array) ($aggregation[self::ES_BUCKETS] ?? []) as $bucket) {
            $bucket = (array) $bucket;

            $data[] = [
                'value' => $this->bucketValue($bucket[self::ES_KEY] ?? ''),
                'count' => (int) ($bucket[self::ES_DOC_COUNT] ?? 0),
            ];
        }

        return $data;
    }

    /**
     * A value bucket's key, with the whole-number float Elasticsearch gives a `double` field's key
     * (`360.0`) returned as an integer (`360`).
     */
    private function bucketValue(mixed $key): mixed
    {
        if (is_float($key) && is_finite($key) && floor($key) === $key && abs($key) < PHP_INT_MAX) {
            return (int) $key;
        }

        return $key;
    }

    /**
     * @param array<string, mixed> $aggregation
     * @return list<array<string, mixed>>
     */
    private function mapRangeBuckets(array $aggregation): array
    {
        $data = [];

        foreach ((array) ($aggregation[self::ES_BUCKETS] ?? []) as $bucket) {
            $bucket = (array) $bucket;

            $data[] = [
                self::KEY_FROM => $bucket[self::KEY_FROM] ?? '',
                self::KEY_TO => $bucket[self::KEY_TO] ?? '',
                'count' => (int) ($bucket[self::ES_DOC_COUNT] ?? 0),
            ];
        }

        return $data;
    }

    /**
     * @param list<array<string, mixed>> $hits
     * @return list<array<string, mixed>>
     */
    private function mapHits(array $hits): array
    {
        $results = [];

        foreach ($hits as $hit) {
            $result = [self::ID_FIELD => [self::FIELD_RAW => (string) ($hit['_id'] ?? '')]];

            $source = is_array($hit['_source'] ?? null) ? $hit['_source'] : [];
            $highlight = is_array($hit[self::ES_HIGHLIGHT] ?? null) ? $hit[self::ES_HIGHLIGHT] : [];
            $fieldNames = array_unique([...array_keys($source), ...array_keys($highlight)]);

            foreach ($fieldNames as $field) {
                $entry = [];

                if (array_key_exists($field, $source)) {
                    $entry[self::FIELD_RAW] = $source[$field];
                }

                // ES returns highlight fragments as a list; take the first as the snippet.
                if (isset($highlight[$field][0])) {
                    $entry[self::FIELD_SNIPPET] = $highlight[$field][0];
                }

                $result[(string) $field] = $entry;
            }

            $results[] = $result;
        }

        return $results;
    }

}
