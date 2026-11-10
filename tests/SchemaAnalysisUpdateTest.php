<?php

declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Tests;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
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
use SilverStripe\SearchLocalElastic\Translators\SchemaTranslator;
use Throwable;

/**
 * Schema update coverage for an index whose analysis settings predate the current definition,
 * run against a live Elasticsearch.
 *
 * Builds a throwaway index without accent folding, runs a schema update through the translator and
 * asserts accent-insensitive matching works once documents are reindexed. Skipped unless the
 * local Elasticsearch is enabled and reachable.
 *
 * @internal
 */
class SchemaAnalysisUpdateTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    private const string INDEX_PREFIX = 'local-elastic-test';

    private const string INDEX_SUFFIX = 'analysis-update';

    private ?ElasticClient $client = null;

    private string $engine = '';

    private string $index = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (!Environment::getEnv('SEARCH_ELASTIC_ENABLED')) {
            $this->markTestSkipped('Needs the local Elasticsearch, which SEARCH_ELASTIC_ENABLED switches on.');
        }

        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            self::INDEX_SUFFIX => ['includeClasses' => [\Page::class => ['fields' => ['title' => true]]]],
        ]);

        $configuration = new IndexConfiguration(self::INDEX_PREFIX);
        $this->engine = $configuration->environmentizeIndex(self::INDEX_SUFFIX);
        $this->index = IndexNaming::toIndex($this->engine);
        $this->client = (new ElasticClientFactory())->create(ElasticClient::class);

        // The current definition without accent folding, as an index built before it was added.
        $definition = (new SchemaMapper($configuration))->indexDefinition(self::INDEX_SUFFIX);
        unset($definition['settings']['analysis']['analyzer']['default']);
        $definition['settings']['analysis']['analyzer']['trigram']['filter'] = ['lowercase', 'trigram'];

        try {
            $this->deleteIndex();
            $this->client->send('PUT', $this->index, $definition);
        } catch (Throwable $e) {
            $this->markTestSkipped('Local Elasticsearch is not reachable: ' . $e->getMessage());
        }

        $this->indexTitle('Māori');
    }

    protected function tearDown(): void
    {
        if ($this->client) {
            $this->deleteIndex();
        }

        parent::tearDown();
    }

    public function testSchemaUpdateBringsAccentFoldingToAnExistingIndex(): void
    {
        $this->assertSame(0, $this->countMatches('maori'), 'The stale index should not fold accents.');

        $httpFactory = new HttpFactory();
        $translator = new SchemaTranslator(
            new PsrResponseFactory($httpFactory, $httpFactory),
            $this->client,
            new SchemaMapper(new IndexConfiguration(self::INDEX_PREFIX)),
        );
        $request = new Request('POST', '/api/v1/' . $this->engine . '/schema', [], '{}');
        $translator->translate(RequestRoute::fromRequest($request), $request);

        $this->indexTitle('Māori');

        $this->assertSame(1, $this->countMatches('maori'));
    }

    /**
     * Index the single test document with the given title, replacing any earlier version.
     *
     * @param string $title - the document title
     */
    private function indexTitle(string $title): void
    {
        $this->client->send('PUT', $this->index . '/_doc/1?refresh=true', ['title' => $title]);
    }

    /**
     * @param string $query - the text to match against the title
     * @return int - the number of documents whose title matches
     */
    private function countMatches(string $query): int
    {
        $response = $this->client->search($this->index, ['query' => ['match' => ['title' => $query]]]);

        return (int) ($response['hits']['total']['value'] ?? 0);
    }

    /**
     * Remove the test index if it exists.
     */
    private function deleteIndex(): void
    {
        if ($this->client->indexExists($this->index)) {
            $this->client->send('DELETE', $this->index);
        }
    }

}
