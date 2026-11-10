<?php

declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Psr\Http\Message\RequestInterface;
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\ElasticTranslatingHttpClient;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Support\SchemaMapper;
use SilverStripe\SearchLocalElastic\Translators\SchemaTranslator;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forager\Service\IndexConfiguration;
use Silverstripe\Search\Client\Client as BifrostClient;

/**
 * Proves the schema seam end-to-end:
 *
 *   real Bifröst SDK Client -> our ElasticTranslatingHttpClient -> SchemaTranslator
 *   -> (mock ES) -> our {"acknowledged": true} body back to the SDK caller.
 *
 * Also asserts the ES `PUT /{index}` body carries the mapping the SchemaMapper
 * builds (so the create path really configures ES).
 *
 * @internal
 */
class SchemaTranslatorTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    /**
     * Analysis settings as ES reports them with `flat_settings` for an index built from the current definition.
     */
    private const array CURRENT_ANALYSIS = [
        'index.analysis.analyzer.default.filter' => ['lowercase', 'asciifolding'],
        'index.analysis.analyzer.default.tokenizer' => 'standard',
        'index.analysis.analyzer.default.type' => 'custom',
        'index.analysis.analyzer.trigram.filter' => ['lowercase', 'asciifolding', 'trigram'],
        'index.analysis.analyzer.trigram.tokenizer' => 'standard',
        'index.analysis.analyzer.trigram.type' => 'custom',
        'index.analysis.filter.trigram.max_shingle_size' => '3',
        'index.analysis.filter.trigram.min_shingle_size' => '2',
        'index.analysis.filter.trigram.type' => 'shingle',
    ];

    /**
     * Analysis settings of an index built before accent folding: no `default` analyzer.
     */
    private const array STALE_ANALYSIS = [
        'index.analysis.analyzer.trigram.filter' => ['lowercase', 'trigram'],
        'index.analysis.analyzer.trigram.tokenizer' => 'standard',
        'index.analysis.analyzer.trigram.type' => 'custom',
        'index.analysis.filter.trigram.max_shingle_size' => '3',
        'index.analysis.filter.trigram.min_shingle_size' => '2',
        'index.analysis.filter.trigram.type' => 'shingle',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            'main' => [
                'includeClasses' => [
                    \Page::class => [
                        'fields' => [
                            'title' => true,
                            'category' => true,
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testSchemaPostCreatesIndexAndAcknowledges(): void
    {
        $esRequests = [];
        // HEAD /{index} (indexExists -> 404 absent), then PUT /{index} (create).
        $mock = new MockHandler([
            new GuzzleResponse(404),
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'acknowledged' => true,
                'index' => 'circleci-main',
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(function (callable $handler) use (&$esRequests) {
            return function (RequestInterface $request, array $options) use ($handler, &$esRequests) {
                $esRequests[] = $request;

                return $handler($request, $options);
            };
        });

        $elasticClient = new ElasticClient(new GuzzleClient(['handler' => $stack, 'http_errors' => false]));

        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $schemaMapper = new SchemaMapper(new IndexConfiguration('circleci'));
        $translator = new SchemaTranslator($responseFactory, $elasticClient, $schemaMapper);
        $ourHttpClient = new ElasticTranslatingHttpClient($responseFactory, [$translator]);
        $sdk = new BifrostClient($ourHttpClient, $httpFactory, $httpFactory);

        // The project opts a field into keyword mapping; the module hardcodes none.
        Config::modify()->set(SchemaMapper::class, 'keyword_fields', ['category']);

        // Issue a schema update exactly as BifrostService::configure() would.
        $response = $sdk->schemaPost('circleci-main', ['title' => 'text', 'category' => 'text']);

        $this->assertSame(['acknowledged' => true], json_decode((string) $response->getBody(), true));

        // Two ES calls: the existence HEAD then the create PUT.
        $this->assertCount(2, $esRequests);
        $this->assertSame('HEAD', $esRequests[0]->getMethod());
        $this->assertSame('PUT', $esRequests[1]->getMethod());
        $this->assertStringContainsString('circleci-main', (string) $esRequests[1]->getUri());
        $this->assertStringNotContainsString('_mapping', (string) $esRequests[1]->getUri());

        // The create PUT body is the SchemaMapper definition (mappings + settings).
        $body = json_decode((string) $esRequests[1]->getBody(), true);
        $this->assertSame('text', $body['mappings']['properties']['title']['type']);
        $this->assertSame(['type' => 'keyword'], $body['mappings']['properties']['category']);
        $this->assertSame('shingle', $body['settings']['analysis']['filter']['trigram']['type']);
    }

    public function testSchemaPostUpdatesMappingWhenIndexExists(): void
    {
        // HEAD /{index} (present), GET its analysis settings (current), then PUT /{index}/_mapping.
        $esRequests = $this->schemaPostAgainst([
            new GuzzleResponse(200),
            $this->jsonResponse(['circleci-main' => ['settings' => self::CURRENT_ANALYSIS]]),
            $this->jsonResponse(['acknowledged' => true]),
        ]);

        $this->assertSame(
            ['HEAD circleci-main', 'GET circleci-main/_settings/index.analysis.*', 'PUT circleci-main/_mapping'],
            $this->describe($esRequests),
        );

        // A mapping update PUTs only the `properties` block (no settings).
        $body = json_decode((string) $esRequests[2]->getBody(), true);
        $this->assertArrayHasKey('properties', $body);
        $this->assertArrayNotHasKey('settings', $body);
    }

    public function testSchemaPostUpdatesStaleAnalysisOnAClosedIndex(): void
    {
        $esRequests = $this->schemaPostAgainst([
            new GuzzleResponse(200),
            $this->jsonResponse(['circleci-main' => ['settings' => self::STALE_ANALYSIS]]),
            ...array_map(fn(): GuzzleResponse => $this->jsonResponse(['acknowledged' => true]), range(1, 4)),
        ]);

        $this->assertSame(
            [
                'HEAD circleci-main',
                'GET circleci-main/_settings/index.analysis.*',
                'POST circleci-main/_close',
                'PUT circleci-main/_settings',
                'POST circleci-main/_open',
                'PUT circleci-main/_mapping',
            ],
            $this->describe($esRequests),
        );

        $body = json_decode((string) $esRequests[3]->getBody(), true);
        $this->assertSame(['analysis'], array_keys($body));
        $this->assertSame(['lowercase', 'asciifolding'], $body['analysis']['analyzer']['default']['filter']);
    }

    /**
     * Run a schema update for the `main` index through the real SDK against a mock ES.
     *
     * @param list<GuzzleResponse> $responses - the mock ES responses, in request order
     * @return list<RequestInterface> - the requests sent to ES
     */
    private function schemaPostAgainst(array $responses): array
    {
        $esRequests = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(function (callable $handler) use (&$esRequests) {
            return function (RequestInterface $request, array $options) use ($handler, &$esRequests) {
                $esRequests[] = $request;

                return $handler($request, $options);
            };
        });

        $elasticClient = new ElasticClient(new GuzzleClient(['handler' => $stack, 'http_errors' => false]));
        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $schemaMapper = new SchemaMapper(new IndexConfiguration('circleci'));
        $translator = new SchemaTranslator($responseFactory, $elasticClient, $schemaMapper);
        $sdk = new BifrostClient(
            new ElasticTranslatingHttpClient($responseFactory, [$translator]),
            $httpFactory,
            $httpFactory,
        );

        $response = $sdk->schemaPost('circleci-main', ['title' => 'text']);

        $this->assertSame(['acknowledged' => true], json_decode((string) $response->getBody(), true));

        return $esRequests;
    }

    /**
     * @param array<string, mixed> $body - the JSON body to respond with
     * @return GuzzleResponse - a 200 response carrying the body
     */
    private function jsonResponse(array $body): GuzzleResponse
    {
        return new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /**
     * @param list<RequestInterface> $requests - the requests sent to ES
     * @return list<string> - each request as its method and path, without the query string
     */
    private function describe(array $requests): array
    {
        return array_map(
            static fn(RequestInterface $request): string => $request->getMethod() . ' '
                . ltrim($request->getUri()->getPath(), '/'),
            $requests,
        );
    }

}
