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
use Silverstripe\Search\Client\Model\Schema;

/**
 * Proves the schema seam end-to-end:
 *
 *   real Bifröst SDK Client -> our ElasticTranslatingHttpClient -> SchemaTranslator
 *   -> (mock ES) -> our {"acknowledged": true} body -> SDK SchemaPostResponse.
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
        $sdk = BifrostClient::create($ourHttpClient);

        // The project opts a field into keyword mapping; the module hardcodes none.
        Config::modify()->set(SchemaMapper::class, 'keyword_fields', ['category']);

        // Issue a schema update exactly as BifrostService::configure() would.
        $schema = new Schema();
        $schema['title'] = 'text';
        $schema['category'] = 'text';
        $response = $sdk->schemaPost('circleci-main', $schema);

        // The SDK deserialised our body into an acknowledged SchemaPostResponse.
        $this->assertTrue($response->getAcknowledged());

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
        $esRequests = [];
        // HEAD /{index} (indexExists -> 200 present), then PUT /{index}/_mapping.
        $mock = new MockHandler([
            new GuzzleResponse(200),
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'acknowledged' => true,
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
        $sdk = BifrostClient::create($ourHttpClient);

        $schema = new Schema();
        $schema['title'] = 'text';
        $response = $sdk->schemaPost('circleci-main', $schema);

        $this->assertTrue($response->getAcknowledged());
        $this->assertCount(2, $esRequests);
        $this->assertSame('PUT', $esRequests[1]->getMethod());
        $this->assertStringContainsString('circleci-main/_mapping', (string) $esRequests[1]->getUri());

        // A mapping update PUTs only the `properties` block (no settings).
        $body = json_decode((string) $esRequests[1]->getBody(), true);
        $this->assertArrayHasKey('properties', $body);
        $this->assertArrayNotHasKey('settings', $body);
    }

}
