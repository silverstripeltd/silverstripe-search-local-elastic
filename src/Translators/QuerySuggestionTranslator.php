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
 * Translates `POST /{engine}/query_suggestion` (Bifröst autocomplete) into an
 * Elasticsearch `_search` using a `multi_match` of `type: bool_prefix` over the
 * `search_as_you_type` `.suggest` sub-fields our {@see \SilverStripe\SearchLocalElastic\Support\SchemaMapper}
 * adds to every text field, then maps the matched field values back into the
 * Bifröst query-suggestion response shape.
 *
 * The emitted body deserialises into
 * {@see \Silverstripe\Search\Client\Model\QuerySuggestionResponse}
 * (`{results: [{raw: "..."}]}`), which
 * {@see \SilverStripe\DiscovererBifrost\Processors\QuerySuggestionsProcessor}
 * reads via `getResults()[]->getRaw()`.
 */
class QuerySuggestionTranslator implements EndpointTranslator
{

    /**
     * Bifröst default suggestion count when the request omits `size`
     * (mirrors {@see \Silverstripe\Search\Client\Model\QuerySuggestionRequest::$size}).
     */
    private const int DEFAULT_SIZE = 10;

    // Bifröst request keys (see QuerySuggestionRequestNormalizer).
    private const string KEY_QUERY = 'query';

    private const string KEY_SIZE = 'size';

    private const string KEY_FIELDS = 'fields';

    // Bifröst response keys (see QuerySuggestionResponseNormalizer / *Value).
    private const string RESPONSE_RESULTS = 'results';

    private const string RESPONSE_RAW = 'raw';

    /**
     * The `search_as_you_type` sub-field our SchemaMapper adds to every text field;
     * suggestion queries target it and its implicit n-gram variants.
     */
    private const string SUGGEST_SUFFIX = '.suggest';

    /**
     * Implicit sub-fields Elasticsearch generates for a `search_as_you_type` field;
     * matching all three is what makes a `bool_prefix` query behave like autocomplete.
     *
     * @var list<string>
     */
    private const array SUGGEST_NGRAMS = ['._2gram', '._3gram'];

    // Elasticsearch body keys.
    private const string ES_SIZE = 'size';

    private const string ES_SOURCE = '_source';

    private const string ES_QUERY = 'query';

    private const string ES_MULTI_MATCH = 'multi_match';

    private const string ES_TYPE = 'type';

    private const string ES_TYPE_BOOL_PREFIX = 'bool_prefix';

    private const string ES_FIELDS = 'fields';

    private const string ES_HITS = 'hits';

    public function __construct(
        private readonly PsrResponseFactory $responseFactory,
        private readonly ElasticClient $client,
    ) {
    }

    public function supports(RequestRoute $route): bool
    {
        return $route->getOperation() === Operation::QuerySuggestion;
    }

    public function translate(RequestRoute $route, RequestInterface $request): ResponseInterface
    {
        $engine = (string) $route->getEngine();
        $payload = $this->decodePayload($request);

        $query = trim((string) ($payload[self::KEY_QUERY] ?? ''));
        $size = $this->resolveSize($payload);
        $fields = $this->resolveFields($payload);

        if ($query === '' || $fields === []) {
            return $this->responseFactory->json([self::RESPONSE_RESULTS => []]);
        }

        $esResponse = $this->client->search(
            IndexNaming::toIndex($engine),
            $this->buildQuery($query, $size, $fields),
        );

        return $this->responseFactory->json($this->mapResponse($esResponse, $fields, $size));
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
     */
    private function resolveSize(array $payload): int
    {
        $size = (int) ($payload[self::KEY_SIZE] ?? self::DEFAULT_SIZE);

        return $size > 0 ? $size : self::DEFAULT_SIZE;
    }

    /**
     * Resolve the suggestion source fields. The request may omit `fields`; in that
     * case the caller can pass no restriction, so we fall back to querying every
     * field's `.suggest` sub-field via the `*.suggest` wildcard.
     *
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    private function resolveFields(array $payload): array
    {
        $fields = $payload[self::KEY_FIELDS] ?? null;

        if (!is_array($fields) || $fields === []) {
            return ['*'];
        }

        return array_values(array_map('strval', $fields));
    }

    /**
     * Build the ES `_search`: a `bool_prefix` `multi_match` over each field's
     * `search_as_you_type` `.suggest` sub-field (and its `._2gram`/`._3gram`
     * variants), returning only the source fields we read suggestions from.
     *
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private function buildQuery(string $query, int $size, array $fields): array
    {
        return [
            self::ES_SIZE => $size,
            self::ES_SOURCE => $this->sourceFields($fields),
            self::ES_QUERY => [
                self::ES_MULTI_MATCH => [
                    self::KEY_QUERY => $query,
                    self::ES_TYPE => self::ES_TYPE_BOOL_PREFIX,
                    self::ES_FIELDS => $this->suggestFields($fields),
                ],
            ],
        ];
    }

    /**
     * Expand each requested field into its `.suggest` sub-field plus the implicit
     * `search_as_you_type` n-gram variants a `bool_prefix` query matches against.
     *
     * @param list<string> $fields
     * @return list<string>
     */
    private function suggestFields(array $fields): array
    {
        $expanded = [];

        foreach ($fields as $field) {
            $base = $field . self::SUGGEST_SUFFIX;
            $expanded[] = $base;

            foreach (self::SUGGEST_NGRAMS as $ngram) {
                $expanded[] = $base . $ngram;
            }
        }

        return $expanded;
    }

    /**
     * The `_source` fields we read suggestion values from. A `*` field selector has
     * no `_source` counterpart, so it becomes "return the whole source".
     *
     * @param list<string> $fields
     * @return list<string>|bool
     */
    private function sourceFields(array $fields): array|bool
    {
        if ($fields === ['*']) {
            return true;
        }

        return $fields;
    }

    /**
     * Collect distinct suggestion strings from the hits' source values and emit the
     * Bifröst `{results: [{raw: "..."}]}` shape, capped at the requested size.
     *
     * @param array<string, mixed> $esResponse
     * @param list<string> $fields
     * @return array<string, list<array<string, string>>>
     */
    private function mapResponse(array $esResponse, array $fields, int $size): array
    {
        $hits = $esResponse[self::ES_HITS][self::ES_HITS] ?? [];
        $suggestions = [];

        foreach ((array) $hits as $hit) {
            $source = (array) (((array) $hit)[self::ES_SOURCE] ?? []);

            foreach ($this->extractValues($source, $fields) as $value) {
                if ($value !== '' && !in_array($value, $suggestions, true)) {
                    $suggestions[] = $value;
                }
            }
        }

        $suggestions = array_slice($suggestions, 0, $size);

        return [
            self::RESPONSE_RESULTS => array_map(
                static fn (string $value): array => [self::RESPONSE_RAW => $value],
                $suggestions,
            ),
        ];
    }

    /**
     * Pull the string values of the suggestion fields out of a hit's `_source`. When
     * no fields were restricted (`*`) every scalar source value is a candidate.
     *
     * @param array<string, mixed> $source
     * @param list<string> $fields
     * @return list<string>
     */
    private function extractValues(array $source, array $fields): array
    {
        $candidates = $fields === ['*']
            ? array_values($source)
            : array_map(static fn (string $field): mixed => $source[$field] ?? null, $fields);

        $values = [];

        foreach ($candidates as $candidate) {
            if (is_scalar($candidate)) {
                $values[] = (string) $candidate;
            }
        }

        return $values;
    }

}
