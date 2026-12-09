<?php

declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forager\Service\IndexConfiguration;
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\Client\ElasticClientFactory;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;
use SilverStripe\SearchLocalElastic\Support\SchemaMapper;
use SilverStripe\SearchLocalElastic\Translators\DocumentsTranslator;
use SilverStripe\SearchLocalElastic\Translators\SearchTranslator;
use Throwable;

/**
 * Coverage for {@see DocumentsTranslator} storing boolean document values as `1`/`0`, as hosted
 * Bifröst does.
 *
 * The request-body cases run against a mocked Elasticsearch. The live case indexes into a throwaway
 * index and is skipped unless the local Elasticsearch is enabled and reachable.
 *
 * @internal
 */
class DocumentsBooleanValuesTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    private const string INDEX_PREFIX = 'local-elastic-test';

    private const string INDEX_SUFFIX = 'documents-booleans';

    private const string ENGINE = self::INDEX_PREFIX . '-' . self::INDEX_SUFFIX;

    private const string UNCONFIGURED_ENGINE = 'local-elastic-test-unknown';

    private const array DOCUMENT = [
        'id' => 'Page-1',
        'featured' => true,
        'archived' => false,
        'flags' => [true, false, 'true'],
        'meta' => ['visible' => true, 'tags' => [false]],
        'title' => 'true',
        'rank' => 7,
        'summary' => null,
    ];

    private const array STORED_DOCUMENT = [
        'id' => 'Page-1',
        'featured' => 1,
        'archived' => 0,
        'flags' => [1, 0, 'true'],
        'meta' => ['visible' => 1, 'tags' => [0]],
        'title' => 'true',
        'rank' => 7,
        'summary' => null,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            self::INDEX_SUFFIX => [
                'includeClasses' => [
                    \Page::class => [
                        'fields' => [
                            'title' => true,
                            'featured' => true,
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testAddedDocumentsStoreBooleansAsOneOrZero(): void
    {
        $esRequests = [];
        $translator = $this->mockedTranslator($esRequests);

        $this->write($translator, 'POST', self::UNCONFIGURED_ENGINE, [self::DOCUMENT]);

        $lines = $this->ndjson($esRequests[0]);
        $this->assertSame(['index' => ['_index' => self::UNCONFIGURED_ENGINE, '_id' => 'Page-1']], $lines[0]);
        $this->assertSame(self::STORED_DOCUMENT, $lines[1]);
    }

    public function testPatchedDocumentsStoreBooleansAsOneOrZero(): void
    {
        $esRequests = [];
        $translator = $this->mockedTranslator($esRequests);

        $this->write($translator, 'PATCH', self::UNCONFIGURED_ENGINE, [self::DOCUMENT]);

        $lines = $this->ndjson($esRequests[0]);
        $this->assertSame(['update' => ['_index' => self::UNCONFIGURED_ENGINE, '_id' => 'Page-1']], $lines[0]);
        $this->assertSame(['doc' => self::STORED_DOCUMENT], $lines[1]);
    }

    /**
     * @return array<string, array{string, int, bool}>
     */
    public static function booleanFilterProvider(): array
    {
        return [
            'a filter on "1" matches a true value' => ['1', 1, true],
            'a filter on "0" matches a false value' => ['0', 1, false],
            'a filter on "true" matches nothing' => ['true', 0, true],
            'a filter on "false" matches nothing' => ['false', 0, false],
        ];
    }

    #[DataProvider('booleanFilterProvider')]
    public function testBooleanValuesFilterAndReturnAsBifrostStoresThem(
        string $filterValue,
        int $expectedCount,
        bool $expectedDocumentValue,
    ): void {
        if (!Environment::getEnv('SEARCH_ELASTIC_ENABLED')) {
            $this->markTestSkipped('Needs the local Elasticsearch, which SEARCH_ELASTIC_ENABLED switches on.');
        }

        $client = (new ElasticClientFactory())->create(ElasticClient::class);

        try {
            $this->deleteIndex($client);
        } catch (Throwable $e) {
            $this->markTestSkipped('Local Elasticsearch is not reachable: ' . $e->getMessage());
        }

        try {
            $this->write($this->translator($client), 'POST', self::ENGINE, [
                ['id' => 'Page-1', 'title' => 'Featured', 'featured' => true],
                ['id' => 'Page-2', 'title' => 'Plain', 'featured' => false],
            ]);

            $results = $this->search($client, ['all' => [['featured' => $filterValue]]]);

            $this->assertCount($expectedCount, $results);

            if ($expectedCount > 0) {
                $this->assertSame($expectedDocumentValue ? 'Page-1' : 'Page-2', $results[0]['id']['raw']);
                $this->assertSame((int) $expectedDocumentValue, $results[0]['featured']['raw']);
            }
        } finally {
            $this->deleteIndex($client);
        }
    }

    /**
     * Send a document write for the given engine through the translator.
     *
     * @param DocumentsTranslator $translator - the translator under test
     * @param string $method - `POST` to add the documents, `PATCH` to update them
     * @param string $engine - the engine to write to
     * @param list<array<string, mixed>> $documents - the documents to write
     */
    private function write(DocumentsTranslator $translator, string $method, string $engine, array $documents): void
    {
        $request = new Request(
            $method,
            '/api/v1/' . $engine . '/documents',
            ['Content-Type' => 'application/json'],
            (string) json_encode($documents),
        );

        $translator->translate(RequestRoute::fromRequest($request), $request);
    }

    /**
     * Run an empty-keyword search with the given filters against the live test index.
     *
     * @param ElasticClient $client - the client for the local Elasticsearch
     * @param array<string, mixed> $filters - the Bifröst `filters` payload
     * @return list<array<string, mixed>> - the Bifröst-shaped results
     */
    private function search(ElasticClient $client, array $filters): array
    {
        $httpFactory = new HttpFactory();
        $translator = new SearchTranslator(
            new PsrResponseFactory($httpFactory, $httpFactory),
            $client,
            new SchemaMapper(new IndexConfiguration(self::INDEX_PREFIX)),
        );
        $request = new Request(
            'POST',
            '/api/v1/' . self::ENGINE . '/search',
            ['Content-Type' => 'application/json'],
            (string) json_encode(['query' => '', 'filters' => $filters]),
        );

        $response = json_decode(
            (string) $translator->translate(RequestRoute::fromRequest($request), $request)->getBody(),
            true,
        );

        return $response['results'];
    }

    /**
     * @param list<RequestInterface> $esRequests - filled with the requests sent to ES
     * @return DocumentsTranslator - a translator backed by an ES mock that acknowledges every request
     */
    private function mockedTranslator(array &$esRequests): DocumentsTranslator
    {
        $acknowledged = new GuzzleResponse(200, ['Content-Type' => 'application/json'], '{"acknowledged":true}');
        $stack = HandlerStack::create(new MockHandler([$acknowledged, clone $acknowledged]));
        $stack->push(function (callable $handler) use (&$esRequests) {
            return function (RequestInterface $request, array $options) use ($handler, &$esRequests) {
                $esRequests[] = $request;

                return $handler($request, $options);
            };
        });

        return $this->translator(new ElasticClient(new GuzzleClient(['handler' => $stack, 'http_errors' => false])));
    }

    /**
     * @param ElasticClient $client - the client the translator writes through
     * @return DocumentsTranslator - a translator using the test index configuration
     */
    private function translator(ElasticClient $client): DocumentsTranslator
    {
        $httpFactory = new HttpFactory();

        return new DocumentsTranslator(
            new PsrResponseFactory($httpFactory, $httpFactory),
            $client,
            new SchemaMapper(new IndexConfiguration(self::INDEX_PREFIX)),
        );
    }

    /**
     * Decode an NDJSON `_bulk` request body into its lines, in order.
     *
     * @param RequestInterface $request - the `_bulk` request
     * @return list<array<string, mixed>> - the decoded lines
     */
    private function ndjson(RequestInterface $request): array
    {
        $lines = array_filter(explode("\n", trim((string) $request->getBody())), static fn (string $line): bool
            => $line !== '');

        return array_values(array_map(static fn (string $line): array => json_decode($line, true), $lines));
    }

    /**
     * Remove the live test index if it exists.
     *
     * @param ElasticClient $client - the client for the local Elasticsearch
     */
    private function deleteIndex(ElasticClient $client): void
    {
        if ($client->indexExists(self::ENGINE)) {
            $client->send('DELETE', self::ENGINE);
        }
    }

}
