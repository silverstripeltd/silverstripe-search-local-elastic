<?php

declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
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
use Throwable;

/**
 * Coverage for {@see DocumentsTranslator} creating a missing index from the index configuration.
 *
 * The request-body cases run against a mocked Elasticsearch. The live case writes to a throwaway
 * index and is skipped unless the local Elasticsearch is enabled and reachable.
 *
 * @internal
 */
class DocumentsIndexCreationTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    private const string INDEX_PREFIX = 'local-elastic-test';

    private const string INDEX_SUFFIX = 'documents-create';

    private const string ENGINE = self::INDEX_PREFIX . '-' . self::INDEX_SUFFIX;

    private const array DOCUMENT = ['id' => 'Page-1', 'title' => 'First', 'published' => '2026-01-01', 'rank' => '7'];

    protected function setUp(): void
    {
        parent::setUp();

        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            self::INDEX_SUFFIX => [
                'includeClasses' => [
                    \Page::class => [
                        'fields' => [
                            'title' => true,
                            'published' => true,
                            'rank' => ['options' => ['type' => 'number']],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testAMissingIndexIsCreatedFromTheConfigurationBeforeTheWrite(): void
    {
        $esRequests = [];
        $translator = $this->mockedTranslator([new GuzzleResponse(404), ...$this->acknowledged(3)], $esRequests);

        $this->addDocument($translator, self::ENGINE);

        $this->assertSame(
            [
                'HEAD ' . self::ENGINE,
                'PUT ' . self::ENGINE,
                'POST ' . self::ENGINE . '/_bulk',
                'POST ' . self::ENGINE . '/_refresh',
            ],
            $this->describe($esRequests),
        );
        $body = json_decode((string) $esRequests[1]->getBody(), true);
        $this->assertSame(['settings', 'mappings'], array_keys($body));
        $this->assertSame('double', $body['mappings']['properties']['rank']['type']);
    }

    public function testAnExistingIndexIsWrittenToDirectly(): void
    {
        $esRequests = [];
        $translator = $this->mockedTranslator([new GuzzleResponse(200), ...$this->acknowledged(2)], $esRequests);

        $this->addDocument($translator, self::ENGINE);

        $this->assertSame(
            ['HEAD ' . self::ENGINE, 'POST ' . self::ENGINE . '/_bulk', 'POST ' . self::ENGINE . '/_refresh'],
            $this->describe($esRequests),
        );
    }

    public function testAnUnconfiguredEngineIsWrittenToWithoutACheck(): void
    {
        $esRequests = [];
        $translator = $this->mockedTranslator($this->acknowledged(2), $esRequests);

        $this->addDocument($translator, 'local-elastic-test-unknown');

        $this->assertSame(
            ['POST local-elastic-test-unknown/_bulk', 'POST local-elastic-test-unknown/_refresh'],
            $this->describe($esRequests),
        );
    }

    public function testAWriteToAMissingLiveIndexUsesTheConfiguredFieldTypes(): void
    {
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
            $this->addDocument($this->translator($client), self::ENGINE);

            $mapping = $client->send('GET', self::ENGINE . '/_mapping');
            $properties = $mapping[self::ENGINE]['mappings']['properties'];

            // Guessed from the document, these would be `date` and `text`.
            $this->assertSame('text', $properties['published']['type']);
            $this->assertSame('double', $properties['rank']['type']);
            $this->assertArrayHasKey('suggest', $properties['title']['fields']);
        } finally {
            $this->deleteIndex($client);
        }
    }

    /**
     * Send a single-document add for the given engine through the translator.
     *
     * @param DocumentsTranslator $translator - the translator under test
     * @param string $engine - the engine to write to
     */
    private function addDocument(DocumentsTranslator $translator, string $engine): void
    {
        $request = new Request(
            'POST',
            '/api/v1/' . $engine . '/documents',
            ['Content-Type' => 'application/json'],
            (string) json_encode([self::DOCUMENT]),
        );

        $translator->translate(RequestRoute::fromRequest($request), $request);
    }

    /**
     * @param list<GuzzleResponse> $responses - the mock ES responses, in request order
     * @param list<RequestInterface> $esRequests - filled with the requests sent to ES
     * @return DocumentsTranslator - a translator backed by the mocked ES
     */
    private function mockedTranslator(array $responses, array &$esRequests): DocumentsTranslator
    {
        $stack = HandlerStack::create(new MockHandler($responses));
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
     * @param int $count - how many responses to build
     * @return list<GuzzleResponse> - 200 responses acknowledging the request
     */
    private function acknowledged(int $count): array
    {
        return array_map(
            static fn(): GuzzleResponse => new GuzzleResponse(
                200,
                ['Content-Type' => 'application/json'],
                (string) json_encode(['acknowledged' => true]),
            ),
            range(1, $count),
        );
    }

    /**
     * @param list<RequestInterface> $requests - the requests sent to ES
     * @return list<string> - each request as its method and path
     */
    private function describe(array $requests): array
    {
        return array_map(
            static fn(RequestInterface $request): string => $request->getMethod() . ' '
                . ltrim($request->getUri()->getPath(), '/'),
            $requests,
        );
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
