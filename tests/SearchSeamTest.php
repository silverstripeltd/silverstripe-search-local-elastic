<?php

declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\ElasticTranslatingHttpClient;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;
use SilverStripe\SearchLocalElastic\Translators\SearchTranslator;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Discoverer\Query\Query;
use SilverStripe\Discoverer\Service\Results\Results;
use SilverStripe\DiscovererBifrost\Processors\SearchResultsProcessor;
use Silverstripe\Search\Client\Client as BifrostClient;
use Silverstripe\Search\Client\Model\SearchRequest;

/**
 * End-to-end proof of the transport-interception seam:
 *
 *   real Bifröst SDK Client  ->  our ElasticTranslatingHttpClient  ->  (mock ES)
 *   ->  our translated Bifröst response  ->  real DiscovererBifrost result processor
 *
 * If this passes, the whole approach is sound: the unchanged Bifrost module code
 * accepts our ES-backed responses and produces the expected discoverer Records.
 *
 * @internal
 */
class SearchSeamTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    public function testSearchRequestIsTranslatedToElasticsearchAndBack(): void
    {
        // 1. Mock the Elasticsearch server with a single-hit _search response.
        $capturedEsRequest = null;
        $mock = new MockHandler([
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'took' => 1,
                'hits' => [
                    'total' => ['value' => 1],
                    'hits' => [[
                        '_id' => 'Page-1',
                        '_source' => [
                            'title' => 'What is Silverstripe CMS',
                            'category' => 'News',
                            'link' => '/what-is-silverstripe-cms/',
                        ],
                    ]],
                ],
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(function (callable $handler) use (&$capturedEsRequest) {
            return function ($request, array $options) use ($handler, &$capturedEsRequest) {
                $capturedEsRequest = $request;

                return $handler($request, $options);
            };
        });

        $elasticClient = new ElasticClient(new GuzzleClient(['handler' => $stack, 'http_errors' => false]));

        // 2. Build the real Bifröst SDK client using our translating transport.
        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $translator = new SearchTranslator($responseFactory, $elasticClient);
        $ourHttpClient = new ElasticTranslatingHttpClient($responseFactory, [$translator]);
        $sdk = BifrostClient::create($ourHttpClient);

        // 3. Issue a Bifröst search exactly as the module would.
        $request = new SearchRequest();
        $request->setQuery('silverstripe');
        $response = $sdk->searchPost('circleci-main', $request);

        // 4. The SDK decodes our body to a stdClass with the Bifröst shape.
        $this->assertSame('circleci-main', $response->meta->engine->name);
        $this->assertSame(1, $response->meta->page->total_results);
        $this->assertCount(1, $response->results);
        $this->assertSame('What is Silverstripe CMS', $response->results[0]->title->raw);

        // 5. The real DiscovererBifrost result processor turns it into Records.
        $query = Query::create();
        $query->setQueryString('silverstripe');
        $results = Results::create(200, $query);
        SearchResultsProcessor::singleton()->getProcessedResults($results, $response);

        $records = $results->getRecords();
        $this->assertSame(1, $records->getTotalItems());

        $record = null;

        foreach ($records as $item) {
            $record = $item;
        }

        $this->assertNotNull($record);
        $this->assertSame('What is Silverstripe CMS', $record->Title->getRaw());
        $this->assertSame('News', $record->Category->getRaw());

        // 6. The ES request we generated is a real _search with the query in it.
        $this->assertNotNull($capturedEsRequest);
        $this->assertSame('POST', $capturedEsRequest->getMethod());
        $this->assertStringContainsString('circleci-main/_search', (string) $capturedEsRequest->getUri());
        $esBody = json_decode((string) $capturedEsRequest->getBody(), true);
        $this->assertSame('silverstripe', $esBody['query']['bool']['must'][0]['bool']['should'][0]['multi_match']['query']);
    }

    public function testHighlightFragmentBecomesRecordSnippet(): void
    {
        $mock = new MockHandler([
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'hits' => [
                    'total' => ['value' => 1],
                    'hits' => [[
                        '_id' => 'Page-1',
                        '_source' => ['title' => 'Open Source', 'elements' => 'full elements text'],
                        'highlight' => ['elements' => ['Create <em>page</em> types and logic']],
                    ]],
                ],
            ])),
        ]);
        $elasticClient = new ElasticClient(new GuzzleClient(['handler' => HandlerStack::create($mock), 'http_errors' => false]));
        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $translator = new SearchTranslator($responseFactory, $elasticClient);
        $sdk = BifrostClient::create(new ElasticTranslatingHttpClient($responseFactory, [$translator]));

        $request = new SearchRequest();
        $request->setQuery('page');
        $response = $sdk->searchPost('circleci-main', $request);

        // The ES highlight fragment is exposed as the field's snippet (formatted) value.
        $this->assertSame('Create <em>page</em> types and logic', $response->results[0]->elements->snippet);
        $this->assertSame('full elements text', $response->results[0]->elements->raw);

        // The real DiscovererBifrost processor surfaces it as the Record's formatted value
        // (the site's teaser is built from this).
        $query = Query::create();
        $query->setQueryString('page');
        $results = Results::create(200, $query);
        SearchResultsProcessor::singleton()->getProcessedResults($results, $response);

        $record = null;

        foreach ($results->getRecords() as $item) {
            $record = $item;
        }

        $this->assertNotNull($record);
        $this->assertSame('Create <em>page</em> types and logic', $record->Elements->getFormatted());
    }

    public function testEqualityFilterBecomesAnElasticsearchTermFilter(): void
    {
        $capturedEsRequest = null;
        $mock = new MockHandler([
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'hits' => ['total' => ['value' => 0], 'hits' => []],
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(function (callable $handler) use (&$capturedEsRequest) {
            return function ($request, array $options) use ($handler, &$capturedEsRequest) {
                $capturedEsRequest = $request;

                return $handler($request, $options);
            };
        });

        $elasticClient = new ElasticClient(new GuzzleClient(['handler' => $stack, 'http_errors' => false]));
        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $translator = new SearchTranslator($responseFactory, $elasticClient);

        // Simulate the App-Search filter body the module produces for an EQUAL filter.
        $body = (string) json_encode([
            'query' => 'anything',
            'filters' => ['all' => [['category' => 'News']], 'any' => [], 'none' => []],
        ]);
        $request = new Request('POST', '/api/v1/circleci-main/search', ['Content-Type' => 'application/json'], $body);

        $translator->translate(RequestRoute::fromRequest($request), $request);

        $esBody = json_decode((string) $capturedEsRequest->getBody(), true);
        $this->assertSame(
            [['term' => ['category' => 'News']]],
            $esBody['query']['bool']['filter'],
        );
    }

    public function testNestedFilterGroupsBecomeNestedBoolClauses(): void
    {
        $capturedEsRequest = null;
        $mock = new MockHandler([
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'hits' => ['total' => ['value' => 0], 'hits' => []],
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(function (callable $handler) use (&$capturedEsRequest) {
            return function ($request, array $options) use ($handler, &$capturedEsRequest) {
                $capturedEsRequest = $request;

                return $handler($request, $options);
            };
        });

        $elasticClient = new ElasticClient(new GuzzleClient(['handler' => $stack, 'http_errors' => false]));
        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $translator = new SearchTranslator($responseFactory, $elasticClient);

        // The body the module produces for two Query::filterAny() calls: each becomes a
        // nested Criteria inside the top-level `all`, and empty blocks are still sent.
        $body = (string) json_encode([
            'query' => '',
            'filters' => [
                'all' => [
                    ['all' => [], 'any' => [['record_id' => '39']], 'none' => []],
                    ['all' => [], 'any' => [['viewer_member_id' => 0], ['viewer_member_id' => 4]], 'none' => []],
                    ['all' => [], 'any' => [], 'none' => []],
                ],
                'any' => [],
                'none' => [],
            ],
        ]);
        $request = new Request('POST', '/api/v1/circleci-main/search', ['Content-Type' => 'application/json'], $body);

        $translator->translate(RequestRoute::fromRequest($request), $request);

        $esBody = json_decode((string) $capturedEsRequest->getBody(), true);
        $this->assertSame(
            [
                ['bool' => [
                    'should' => [['term' => ['record_id' => '39']]],
                    'minimum_should_match' => 1,
                ]],
                ['bool' => [
                    'should' => [
                        ['term' => ['viewer_member_id' => 0]],
                        ['term' => ['viewer_member_id' => 4]],
                    ],
                    'minimum_should_match' => 1,
                ]],
                ['bool' => []],
            ],
            $esBody['query']['bool']['filter'],
        );
        $this->assertArrayNotHasKey('should', $esBody['query']['bool']);
    }

}
