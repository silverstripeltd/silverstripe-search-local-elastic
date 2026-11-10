<?php

declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Tests;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forager\Service\IndexConfiguration;
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\Client\ElasticClientFactory;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;
use SilverStripe\SearchLocalElastic\Support\IndexNaming;
use SilverStripe\SearchLocalElastic\Support\SchemaMapper;
use SilverStripe\SearchLocalElastic\Translators\Search\BoostFunctionBuilder;
use SilverStripe\SearchLocalElastic\Translators\SearchTranslator;
use Throwable;

/**
 * Ranking coverage for query-time boosts, run against a live Elasticsearch.
 *
 * Indexes a few documents into a throwaway index and asserts the order a boosted search
 * returns them in, which a request-body assertion cannot show. Skipped unless the
 * local Elasticsearch is enabled and reachable.
 *
 * @internal
 */
class SearchBoostsRankingTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    private const string INDEX_PREFIX = 'local-elastic-test';

    private const string INDEX_SUFFIX = 'boost-ranking';

    private ?ElasticClient $client = null;

    private string $engine = '';

    /**
     * The indexed documents, keyed by ID. `none` has no `popularity`.
     */
    private const array DOCUMENTS = [
        'half' => ['featured' => 'half', 'popularity' => 500],
        'one' => ['featured' => 'one', 'popularity' => 600],
        'none' => ['featured' => 'none'],
    ];

    /**
     * Each case lists the leading IDs it expects, so documents left tied are not asserted.
     *
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function rankingProvider(): array
    {
        return [
            'a factor below 1 still lifts matching documents' => [
                ['featured' => [['type' => 'value', 'factor' => 0.5, 'value' => ['half']]]],
                ['half'],
            ],
            'documents matching no boost rank below every boosted document' => [
                [
                    'featured' => [
                        ['type' => 'value', 'factor' => 0.5, 'value' => ['half']],
                        ['type' => 'value', 'factor' => 1.0, 'value' => ['one']],
                    ],
                ],
                ['one', 'half', 'none'],
            ],
            'a document missing the proximity field gains nothing from it' => [
                [
                    'popularity' => [
                        ['type' => 'proximity', 'factor' => 5.0, 'center' => '500', 'function' => 'gaussian'],
                    ],
                ],
                ['half', 'one', 'none'],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!Environment::getEnv('SEARCH_ELASTIC_ENABLED')) {
            $this->markTestSkipped('Needs the local Elasticsearch, which SEARCH_ELASTIC_ENABLED switches on.');
        }

        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            self::INDEX_SUFFIX => [
                'includeClasses' => [
                    \Page::class => [
                        'fields' => [
                            'featured' => true,
                            'popularity' => ['options' => ['type' => 'number']],
                        ],
                    ],
                ],
            ],
        ]);

        $configuration = new IndexConfiguration(self::INDEX_PREFIX);
        $this->engine = $configuration->environmentizeIndex(self::INDEX_SUFFIX);
        $this->client = (new ElasticClientFactory())->create(ElasticClient::class);
        $index = IndexNaming::toIndex($this->engine);
        $definition = (new SchemaMapper($configuration))->indexDefinition(self::INDEX_SUFFIX);

        try {
            $this->deleteIndex();
            $this->client->send('PUT', $index, $definition);
        } catch (Throwable $e) {
            $this->markTestSkipped('Local Elasticsearch is not reachable: ' . $e->getMessage());
        }

        $operations = [];

        foreach (self::DOCUMENTS as $id => $document) {
            $operations[] = ['index' => ['_id' => $id]];
            $operations[] = $document;
        }

        $this->client->bulk($index, $operations);
        $this->client->send('POST', $index . '/_refresh');
    }

    protected function tearDown(): void
    {
        if ($this->client) {
            $this->deleteIndex();
        }

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $boosts
     * @param list<string> $expectedLeaders
     */
    #[DataProvider('rankingProvider')]
    public function testBoostsRankByTheirFactor(array $boosts, array $expectedLeaders): void
    {
        $ids = $this->searchIds($boosts);

        $this->assertSame($expectedLeaders, array_slice($ids, 0, count($expectedLeaders)));
    }

    /**
     * Run an empty-keyword search with the given boosts and return the result IDs in rank order.
     *
     * @param array<string, mixed> $boosts - the Bifröst `boosts` payload
     * @return list<string> - the IDs of the returned documents, best first
     */
    private function searchIds(array $boosts): array
    {
        $schemaMapper = new SchemaMapper(new IndexConfiguration(self::INDEX_PREFIX));
        $httpFactory = new HttpFactory();
        $translator = new SearchTranslator(
            new PsrResponseFactory($httpFactory, $httpFactory),
            $this->client,
            $schemaMapper,
            new BoostFunctionBuilder($schemaMapper),
        );
        $request = new Request(
            'POST',
            '/api/v1/' . $this->engine . '/search',
            ['Content-Type' => 'application/json'],
            (string) json_encode(['query' => '', 'boosts' => $boosts]),
        );

        $response = json_decode(
            (string) $translator->translate(RequestRoute::fromRequest($request), $request)->getBody(),
            true,
        );

        return array_map(static fn(array $result): string => $result['id']['raw'], $response['results']);
    }

    /**
     * Remove the test index if it exists.
     */
    private function deleteIndex(): void
    {
        $index = IndexNaming::toIndex($this->engine);

        if ($this->client->indexExists($index)) {
            $this->client->send('DELETE', $index);
        }
    }

}
