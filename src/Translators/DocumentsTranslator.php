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
 * Translates every Bifröst document operation into the equivalent Elasticsearch
 * call and maps the result back into the response shape the Bifröst SDK endpoint
 * deserialises.
 *
 * | Bifröst op (method path)      | ES call(s)                         | SDK Model emitted             |
 * |-------------------------------|------------------------------------|-------------------------------|
 * | POST   /{engine}/documents      | `_bulk` index + `_refresh`         | `DocumentPostPatchResponse[]` |
 * | PATCH  /{engine}/documents      | `_bulk` update(doc) + `_refresh`   | `DocumentPostPatchResponse[]` |
 * | DELETE /{engine}/documents      | `_bulk` delete + `_refresh`        | `DocumentsDeleteResponse[]`   |
 * | GET    /{engine}/documents      | `_mget`                            | stdClass `{results:[...]}`    |
 * | POST   /{engine}/documents/list | `_search {match_all}` + from/size  | `DocumentListResponse`        |
 *
 * The response bodies below were derived from each endpoint's `transformResponseBody`
 * and the matching Model/Normalizer in
 * `vendor/silverstripe/silverstripe-search-client-php`.
 */
class DocumentsTranslator implements EndpointTranslator
{

    /** The forager id field ({@see \SilverStripe\Forager\Service\IndexConfiguration::$id_field}). */
    private const string ID_FIELD = 'id';

    private const string DELETED_FIELD = 'deleted';

    private const string RESULTS_KEY = 'results';

    private const string META_KEY = 'meta';

    private const string PAGE_KEY = 'page';

    /** Non-empty marker; local ES has no notion of a Bifröst request id. */
    private const string REQUEST_ID = 'local-elasticsearch';

    private const int DEFAULT_PAGE_SIZE = 10;

    // Elasticsearch `_bulk` action keys and paths.
    private const string BULK_INDEX = 'index';

    private const string BULK_UPDATE = 'update';

    private const string BULK_DELETE = 'delete';

    private const string BULK_INDEX_KEY = '_index';

    private const string BULK_ID_KEY = '_id';

    private const string BULK_DOC_KEY = 'doc';

    private const string REFRESH_PATH = '/_refresh';

    private const string MGET_PATH = '/_mget';

    /**
     * @var Operation[]
     */
    private const array SUPPORTED = [
        Operation::DocumentsAdd,
        Operation::DocumentsPatch,
        Operation::DocumentsDelete,
        Operation::DocumentsGet,
        Operation::DocumentsList,
    ];

    /**
     * Without a schema mapper, a write to a missing index is left for ES to handle.
     *
     * @param PsrResponseFactory $responseFactory - builds the Bifröst-shaped response
     * @param ElasticClient $client - the client for the local Elasticsearch
     * @param SchemaMapper|null $schemaMapper - builds a missing index from the index configuration
     */
    public function __construct(
        private readonly PsrResponseFactory $responseFactory,
        private readonly ElasticClient $client,
        private readonly ?SchemaMapper $schemaMapper = null,
    ) {
    }

    public function supports(RequestRoute $route): bool
    {
        return in_array($route->getOperation(), self::SUPPORTED, true);
    }

    public function translate(RequestRoute $route, RequestInterface $request): ResponseInterface
    {
        $engine = (string) $route->getEngine();
        $index = IndexNaming::toIndex($engine);
        $payload = $this->decodePayload($request);

        return match ($route->getOperation()) {
            Operation::DocumentsAdd => $this->add($engine, $index, $payload),
            Operation::DocumentsPatch => $this->patch($engine, $index, $payload),
            Operation::DocumentsDelete => $this->delete($engine, $index, $payload),
            Operation::DocumentsGet => $this->get($index, $payload),
            Operation::DocumentsList => $this->list($index, $payload),
            default => $this->responseFactory->json([]),
        };
    }

    /**
     * Bulk-index a list of documents (`_id` = the document's `id` field), refresh
     * the index so they are immediately searchable, and echo one `{id}` per doc.
     *
     * @param string $engine - the Bifröst engine name the documents belong to
     * @param string $index - the ES index the engine maps to
     * @param list<array<string, mixed>> $documents
     */
    private function add(string $engine, string $index, array $documents): ResponseInterface
    {
        $operations = [];

        foreach ($documents as $document) {
            $id = (string) ($document[self::ID_FIELD] ?? '');
            $operations[] = [self::BULK_INDEX => $this->action($index, $id)];
            $operations[] = $this->storedValues($document);
        }

        return $this->bulkAndRespond($engine, $index, $operations, $this->idResponses($documents));
    }

    /**
     * Bulk-update the given documents by `id` (partial `doc` merge), refresh, and
     * echo one `{id}` per doc — mirroring {@see add()}.
     *
     * @param string $engine - the Bifröst engine name the documents belong to
     * @param string $index - the ES index the engine maps to
     * @param list<array<string, mixed>> $documents
     */
    private function patch(string $engine, string $index, array $documents): ResponseInterface
    {
        $operations = [];

        foreach ($documents as $document) {
            $id = (string) ($document[self::ID_FIELD] ?? '');
            $operations[] = [self::BULK_UPDATE => $this->action($index, $id)];
            $operations[] = [self::BULK_DOC_KEY => $this->storedValues($document)];
        }

        return $this->bulkAndRespond($engine, $index, $operations, $this->idResponses($documents));
    }

    /**
     * Bulk-delete documents by id, refresh, and report `{id, deleted:true}` per id.
     *
     * @param string $engine - the Bifröst engine name the documents belong to
     * @param string $index - the ES index the engine maps to
     * @param list<string> $ids
     */
    private function delete(string $engine, string $index, array $ids): ResponseInterface
    {
        $operations = [];
        $response = [];

        foreach ($ids as $id) {
            $id = (string) $id;
            $operations[] = [self::BULK_DELETE => $this->action($index, $id)];
            $response[] = [self::ID_FIELD => $id, self::DELETED_FIELD => true];
        }

        return $this->bulkAndRespond($engine, $index, $operations, $response);
    }

    /**
     * Fetch documents by id via `_mget` and return `{results: [source, ...]}` for
     * every id that exists.
     *
     * @param list<string> $ids
     */
    private function get(string $index, array $ids): ResponseInterface
    {
        if (!$ids) {
            return $this->responseFactory->json([self::RESULTS_KEY => []]);
        }

        $esResponse = $this->client->send('GET', $index . self::MGET_PATH, [
            'ids' => array_values(array_map(static fn ($id): string => (string) $id, $ids)),
        ]);

        $results = [];

        foreach ($esResponse['docs'] ?? [] as $doc) {
            if (($doc['found'] ?? false) === true) {
                $results[] = $doc['_source'] ?? [];
            }
        }

        return $this->responseFactory->json([self::RESULTS_KEY => $results]);
    }

    /**
     * List documents via `_search {match_all}` with `from`/`size` pagination and
     * map to the `DocumentListResponse` shape (meta.page totals + results sources).
     *
     * @param array<string, mixed> $payload
     */
    private function list(string $index, array $payload): ResponseInterface
    {
        $size = max(1, (int) ($payload[self::PAGE_KEY]['size'] ?? self::DEFAULT_PAGE_SIZE));
        $current = max(1, (int) ($payload[self::PAGE_KEY]['current'] ?? 1));

        $esResponse = $this->client->search($index, [
            'from' => ($current - 1) * $size,
            'size' => $size,
            'query' => ['match_all' => (object) []],
        ]);

        $hits = $esResponse['hits']['hits'] ?? [];
        $total = (int) ($esResponse['hits']['total']['value'] ?? count($hits));

        return $this->responseFactory->json([
            self::META_KEY => [
                'request_id' => self::REQUEST_ID,
                self::PAGE_KEY => [
                    'current' => $current,
                    'size' => $size,
                    'total_pages' => (int) ceil($total / $size),
                    'total_results' => $total,
                ],
            ],
            self::RESULTS_KEY => $this->sources($hits),
        ]);
    }

    /**
     * Run the bulk operations (if any), refresh the index, and return the prepared
     * response body. Refresh keeps add/patch/delete immediately visible to search.
     *
     * @param string $engine - the Bifröst engine name the operations target
     * @param string $index - the ES index the engine maps to
     * @param list<array<string, mixed>> $operations
     * @param list<array<string, mixed>> $response
     */
    private function bulkAndRespond(
        string $engine,
        string $index,
        array $operations,
        array $response,
    ): ResponseInterface {
        if ($operations) {
            $this->ensureIndex($engine, $index);
            $this->client->bulk($index, $operations);
            $this->client->send('POST', $index . self::REFRESH_PATH);
        }

        return $this->responseFactory->json($response);
    }

    /**
     * Create a missing index from the index configuration before documents are written to it.
     *
     * An engine the configuration does not know is left for ES to handle.
     *
     * @param string $engine - the Bifröst engine name the write targets
     * @param string $index - the ES index the engine maps to
     */
    private function ensureIndex(string $engine, string $index): void
    {
        $suffix = $this->schemaMapper?->resolveSuffix($engine);

        if ($suffix === null || $this->client->indexExists($index)) {
            return;
        }

        // Left to ES, the write would create the index with field types guessed from the document,
        // which a later schema update cannot change.
        $this->client->send('PUT', $index, $this->schemaMapper->indexDefinition($suffix));
    }

    /**
     * Convert a document's values to the form hosted Bifröst stores them in.
     *
     * Bifröst stores a boolean as `1` or `0`, so a filter on `'1'` matches it and a filter on `'true'`
     * does not. Elasticsearch would keep a JSON boolean as `true`/`false` in the `keyword` sub-field,
     * letting a `'true'` filter match locally that finds nothing against Bifröst. Booleans inside
     * list or object values are converted too.
     *
     * @param array<mixed> $values - a document, or a list or object value within one
     * @return array<mixed> - the values with every boolean replaced by `1` or `0`
     */
    private function storedValues(array $values): array
    {
        return array_map(
            fn (mixed $value): mixed => match (true) {
                is_bool($value) => (int) $value,
                is_array($value) => $this->storedValues($value),
                default => $value,
            },
            $values,
        );
    }

    /**
     * @return array<string, string>
     */
    private function action(string $index, string $id): array
    {
        return [self::BULK_INDEX_KEY => $index, self::BULK_ID_KEY => $id];
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @return list<array<string, string>>
     */
    private function idResponses(array $documents): array
    {
        return array_map(
            static fn (array $document): array => [self::ID_FIELD => (string) ($document[self::ID_FIELD] ?? '')],
            $documents,
        );
    }

    /**
     * @param list<array<string, mixed>> $hits
     * @return list<array<string, mixed>>
     */
    private function sources(array $hits): array
    {
        return array_values(array_map(
            static fn (array $hit): array => (array) ($hit['_source'] ?? []),
            $hits,
        ));
    }

    /**
     * @return array<string, mixed>|list<mixed>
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
