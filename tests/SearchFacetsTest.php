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
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\ElasticTranslatingHttpClient;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;
use SilverStripe\SearchLocalElastic\Support\SchemaMapper;
use SilverStripe\SearchLocalElastic\Translators\SearchTranslator;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Discoverer\Query\Query;
use SilverStripe\Discoverer\Service\Results\Results;
use SilverStripe\DiscovererBifrost\Processors\SearchResultsProcessor;
use SilverStripe\Forager\Service\IndexConfiguration;
use Silverstripe\Search\Client\Client as BifrostClient;
use Silverstripe\Search\Client\Model\SearchRequest;

/**
 * WP3 facet/weighting/result-field coverage for {@see SearchTranslator}.
 *
 * Mirrors {@see SearchSeamTest}: a Guzzle MockHandler stands in for Elasticsearch
 * and captures the emitted `_search` body, and where it matters the real Bifröst
 * SDK + real DiscovererBifrost result processor consume our translated response.
 *
 * @internal
 */
class SearchFacetsTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function searchFieldsProvider(): array
    {
        return [
            'weighted fields become field^weight' => [
                ['title' => ['weight' => 5], 'body' => ['weight' => 2]],
                ['title^5', 'body^2'],
            ],
            'weightless field omits the caret' => [
                ['title' => [], 'body' => ['weight' => 3]],
                ['title', 'body^3'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $searchFields
     * @param list<string> $expectedFields
     */
    #[DataProvider('searchFieldsProvider')]
    public function testSearchFieldWeightingBuildsBoostedMultiMatch(
        array $searchFields,
        array $expectedFields,
    ): void {
        $esBody = $this->translateAndCapture([
            'query' => 'silverstripe',
            'search_fields' => $searchFields,
        ]);

        $this->assertSame(
            $expectedFields,
            $esBody['query']['bool']['must'][0]['bool']['should'][0]['multi_match']['fields'],
        );
    }

    public function testSortOnATextFieldUsesItsKeywordSubField(): void
    {
        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            'main' => [
                'includeClasses' => [
                    \Page::class => [
                        'fields' => [
                            'title' => true,
                            'rank' => ['options' => ['type' => 'number']],
                        ],
                    ],
                ],
            ],
        ]);

        $esBody = $this->translateAndCapture(
            ['query' => '', 'sort' => [['title' => 'asc'], ['rank' => 'desc']]],
            new SchemaMapper(new IndexConfiguration('circleci')),
        );

        $this->assertSame([['title.keyword' => 'asc'], ['rank' => 'desc']], $esBody['sort']);
    }

    public function testSortIsPassedThroughWithoutASchemaMapper(): void
    {
        $esBody = $this->translateAndCapture(['query' => '', 'sort' => [['title' => 'ASC']]]);

        $this->assertSame([['title' => 'asc']], $esBody['sort']);
    }

    public function testExactMatchFiltersOnATextFieldUseItsKeywordSubField(): void
    {
        $this->configureFilterFields();

        $esBody = $this->translateAndCapture(
            [
                'query' => '',
                'filters' => [
                    'all' => [
                        ['title' => 'Bay of Plenty'],
                        ['category' => ['Auckland', 'Te Reo Māori']],
                        ['rank' => 5],
                    ],
                    'any' => [],
                    'none' => [['title' => 'Archived']],
                ],
            ],
            new SchemaMapper(new IndexConfiguration('circleci')),
        );

        $this->assertSame(
            [
                ['term' => ['title.keyword' => 'Bay of Plenty']],
                ['terms' => ['category.keyword' => ['Auckland', 'Te Reo Māori']]],
                ['term' => ['rank' => 5]],
            ],
            $esBody['query']['bool']['filter'],
        );
        $this->assertSame([['term' => ['title.keyword' => 'Archived']]], $esBody['query']['bool']['must_not']);
    }

    public function testExactMatchFiltersInsideNestedGroupsUseTheKeywordSubField(): void
    {
        $this->configureFilterFields();

        $esBody = $this->translateAndCapture(
            [
                'query' => '',
                'filters' => [
                    'all' => [
                        ['all' => [], 'any' => [['title' => 'Family Law'], ['rank' => 3]], 'none' => []],
                    ],
                    'any' => [],
                    'none' => [],
                ],
            ],
            new SchemaMapper(new IndexConfiguration('circleci')),
        );

        $this->assertSame(
            [
                ['bool' => [
                    'should' => [
                        ['term' => ['title.keyword' => 'Family Law']],
                        ['term' => ['rank' => 3]],
                    ],
                    'minimum_should_match' => 1,
                ]],
            ],
            $esBody['query']['bool']['filter'],
        );
    }

    public function testExactMatchFilterOnAConfiguredKeywordFieldUsesTheFieldItself(): void
    {
        $this->configureFilterFields();
        Config::modify()->set(SchemaMapper::class, 'keyword_fields', ['category']);

        $esBody = $this->translateAndCapture(
            ['query' => '', 'filters' => ['all' => [['category' => 'Auckland']]]],
            new SchemaMapper(new IndexConfiguration('circleci')),
        );

        $this->assertSame([['term' => ['category' => 'Auckland']]], $esBody['query']['bool']['filter']);
    }

    public function testRangeFilterKeepsTheFieldAsGiven(): void
    {
        $this->configureFilterFields();

        $esBody = $this->translateAndCapture(
            ['query' => '', 'filters' => ['all' => [['rank' => ['from' => 1, 'to' => 5]]]]],
            new SchemaMapper(new IndexConfiguration('circleci')),
        );

        $this->assertSame(
            [['range' => ['rank' => ['gte' => 1, 'lt' => 5]]]],
            $esBody['query']['bool']['filter'],
        );
    }

    public function testFilterFieldIsPassedThroughWithoutASchemaMapper(): void
    {
        $esBody = $this->translateAndCapture(
            ['query' => '', 'filters' => ['all' => [['title' => 'Bay of Plenty']]]],
        );

        $this->assertSame([['term' => ['title' => 'Bay of Plenty']]], $esBody['query']['bool']['filter']);
    }

    public function testAbsentSearchFieldsDefaultsToAllFields(): void
    {
        $esBody = $this->translateAndCapture(['query' => 'silverstripe']);

        $this->assertSame(['*'], $esBody['query']['bool']['must'][0]['bool']['should'][0]['multi_match']['fields']);
    }

    public function testKeywordAlsoMatchesWordPrefixesOnTheSuggestSubFields(): void
    {
        $esBody = $this->translateAndCapture([
            'query' => 'law',
            'search_fields' => ['title' => ['weight' => 3], 'summary' => []],
        ]);

        $match = $esBody['query']['bool']['must'][0]['bool'];

        $this->assertSame(1, $match['minimum_should_match']);
        $this->assertSame(
            [
                'query' => 'law',
                'type' => 'bool_prefix',
                'fields' => [
                    'title.suggest^3',
                    'title.suggest._2gram^3',
                    'title.suggest._3gram^3',
                    'summary.suggest',
                    'summary.suggest._2gram',
                    'summary.suggest._3gram',
                ],
            ],
            $match['should'][1]['multi_match'],
        );
    }

    public function testKeywordWholeWordMatchToleratesTypos(): void
    {
        $esBody = $this->translateAndCapture(['query' => 'nullam']);

        $multiMatch = $esBody['query']['bool']['must'][0]['bool']['should'][0]['multi_match'];

        $this->assertSame('AUTO', $multiMatch['fuzziness']);
        $this->assertTrue($multiMatch['lenient']);
    }

    public function testKeywordPrefixMatchesEveryFieldWhenNoSearchFieldsAreGiven(): void
    {
        $esBody = $this->translateAndCapture(['query' => 'law']);

        $this->assertSame(
            ['*.suggest', '*.suggest._2gram', '*.suggest._3gram'],
            $esBody['query']['bool']['must'][0]['bool']['should'][1]['multi_match']['fields'],
        );
    }

    public function testWhitespaceOnlyQueryMatchesAllDocuments(): void
    {
        $esBody = $this->translateAndCapture(['query' => ' ']);

        $this->assertEquals([['match_all' => []]], $esBody['query']['bool']['must']);
    }

    public function testResultFieldsSetSourceAndAlwaysIncludeId(): void
    {
        $esBody = $this->translateAndCapture([
            'query' => 'silverstripe',
            'result_fields' => [
                'title' => ['raw' => (object) []],
                'link' => ['raw' => (object) []],
            ],
        ]);

        $this->assertSame(['title', 'link', 'id'], $esBody['_source']);
    }

    public function testValueFacetBuildsTermsAggregationOnKeywordSubField(): void
    {
        $esBody = $this->translateAndCapture([
            'query' => 'silverstripe',
            'facets' => [
                'category' => [['type' => 'value', 'name' => 'category', 'size' => 5]],
            ],
        ]);

        $this->assertSame(
            ['field' => 'category.keyword', 'size' => 5],
            $esBody['aggs']['category']['terms'],
        );
    }

    public function testValueFacetOnConfiguredKeywordFieldAggregatesDirectly(): void
    {
        // A project opts a field into top-level `keyword`; the module has no such
        // field baked in. Facets then aggregate on it directly (no `.keyword`).
        Config::modify()->set(SchemaMapper::class, 'keyword_fields', ['tenant']);

        $esBody = $this->translateAndCapture([
            'query' => 'silverstripe',
            'facets' => [
                'tenant' => [['type' => 'value']],
            ],
        ]);

        $this->assertSame(
            ['field' => 'tenant', 'size' => 10],
            $esBody['aggs']['tenant']['terms'],
        );
    }

    public function testValueFacetsAggregateOnTheFieldMatchingItsConfiguredType(): void
    {
        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            'main' => [
                'includeClasses' => [
                    \Page::class => [
                        'fields' => [
                            'title' => true,
                            'rank' => ['options' => ['type' => 'number']],
                            'tenant' => true,
                        ],
                    ],
                ],
            ],
        ]);
        Config::modify()->set(SchemaMapper::class, 'keyword_fields', ['tenant']);

        $esBody = $this->translateAndCapture(
            [
                'query' => '',
                'facets' => [
                    'rank' => [['type' => 'value']],
                    'title' => [['type' => 'value']],
                    'mystery' => [['type' => 'value']],
                    'tenant' => [['type' => 'value']],
                ],
            ],
            new SchemaMapper(new IndexConfiguration('circleci')),
        );

        $this->assertSame('rank', $esBody['aggs']['rank']['terms']['field']);
        $this->assertSame('title.keyword', $esBody['aggs']['title']['terms']['field']);
        $this->assertSame('mystery.keyword', $esBody['aggs']['mystery']['terms']['field']);
        $this->assertSame('tenant', $esBody['aggs']['tenant']['terms']['field']);
    }

    public function testWholeNumberFloatFacetKeysAreReturnedAsIntegers(): void
    {
        $mock = new MockHandler([
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'hits' => ['total' => ['value' => 0], 'hits' => []],
                'aggregations' => [
                    'rank' => [
                        'buckets' => [
                            ['key' => 360.0, 'doc_count' => 2],
                            ['key' => 1.5, 'doc_count' => 1],
                        ],
                    ],
                ],
            ], JSON_PRESERVE_ZERO_FRACTION)),
        ]);

        $elasticClient = new ElasticClient(new GuzzleClient(['handler' => HandlerStack::create($mock), 'http_errors' => false]));
        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $translator = new SearchTranslator($responseFactory, $elasticClient);

        $request = new Request(
            'POST',
            '/api/v1/circleci-main/search',
            ['Content-Type' => 'application/json'],
            (string) json_encode(['query' => '', 'facets' => ['rank' => [['type' => 'value']]]]),
        );
        $body = (string) $translator->translate(RequestRoute::fromRequest($request), $request)->getBody();

        $data = json_decode($body, true)['facets']['rank'][0]['data'];

        $this->assertSame(360, $data[0]['value']);
        $this->assertSame(1.5, $data[1]['value']);
    }

    public function testSnippetResultFieldBuildsHighlightClause(): void
    {
        $esBody = $this->translateAndCapture([
            'query' => 'silverstripe',
            'result_fields' => [
                'title' => ['raw' => []],
                'elements' => ['snippet' => ['size' => 160]],
            ],
        ]);

        // Snippet-requested field => ES highlight (with a no-match excerpt); raw field is not highlighted.
        $this->assertFalse($esBody['highlight']['require_field_match']);
        $this->assertSame(
            ['fragment_size' => 160, 'number_of_fragments' => 1, 'no_match_size' => 160],
            $esBody['highlight']['fields']['elements'],
        );
        $this->assertArrayNotHasKey('title', $esBody['highlight']['fields']);
    }

    public function testRangeFacetBuildsRangeAggregation(): void
    {
        $esBody = $this->translateAndCapture([
            'query' => 'silverstripe',
            'facets' => [
                'price' => [[
                    'type' => 'range',
                    'ranges' => [['from' => 0, 'to' => 100], ['from' => 100]],
                ]],
            ],
        ]);

        $this->assertSame(
            [
                'field' => 'price',
                'ranges' => [['from' => 0, 'to' => 100], ['from' => 100]],
            ],
            $esBody['aggs']['price']['range'],
        );
    }

    public function testValueFacetAggregationsMapIntoBifrostFacetsAndProcessorAccepts(): void
    {
        $mock = new MockHandler([
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'hits' => [
                    'total' => ['value' => 3],
                    'hits' => [[
                        '_id' => 'Page-1',
                        '_source' => ['title' => 'A page', 'category' => 'News'],
                    ]],
                ],
                'aggregations' => [
                    'category' => [
                        'buckets' => [
                            ['key' => 'News', 'doc_count' => 2],
                            ['key' => 'Blog', 'doc_count' => 1],
                        ],
                    ],
                ],
            ])),
        ]);

        $elasticClient = new ElasticClient(new GuzzleClient(['handler' => HandlerStack::create($mock), 'http_errors' => false]));
        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $translator = new SearchTranslator($responseFactory, $elasticClient);
        $ourHttpClient = new ElasticTranslatingHttpClient($responseFactory, [$translator]);
        $sdk = BifrostClient::create($ourHttpClient);

        $request = new SearchRequest();
        $request->setQuery('silverstripe');
        $request->setFacets(['category' => [['type' => 'value', 'name' => 'category']]]);
        $response = $sdk->searchPost('circleci-main', $request);

        // The translated response carries the Bifröst facets block verbatim.
        $this->assertSame('category', $response->facets->category[0]->name);
        $this->assertSame('value', $response->facets->category[0]->type);
        $this->assertSame('News', $response->facets->category[0]->data[0]->value);
        $this->assertSame(2, $response->facets->category[0]->data[0]->count);

        // The real DiscovererBifrost result processor accepts and exposes the facet.
        $query = Query::create();
        $query->setQueryString('silverstripe');
        $results = Results::create(200, $query);
        SearchResultsProcessor::singleton()->getProcessedResults($results, $response);

        $facets = $results->getFacets()->toArray();
        $this->assertCount(1, $facets);

        $facet = $facets[0];
        $this->assertSame('category', $facet->getFieldName());
        $this->assertSame('value', $facet->getType());

        $data = $facet->getData()->toArray();
        $this->assertCount(2, $data);
        $this->assertSame('News', $data[0]->getValue());
        $this->assertSame(2, $data[0]->getCount());
        $this->assertSame('Blog', $data[1]->getValue());
        $this->assertSame(1, $data[1]->getCount());
    }

    public function testRangeFacetAggregationsMapIntoBifrostFacets(): void
    {
        $mock = new MockHandler([
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'hits' => ['total' => ['value' => 0], 'hits' => []],
                'aggregations' => [
                    'price' => [
                        'buckets' => [
                            ['from' => 0, 'to' => 100, 'doc_count' => 4],
                            ['from' => 100, 'doc_count' => 1],
                        ],
                    ],
                ],
            ])),
        ]);

        $elasticClient = new ElasticClient(new GuzzleClient(['handler' => HandlerStack::create($mock), 'http_errors' => false]));
        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $translator = new SearchTranslator($responseFactory, $elasticClient);
        $ourHttpClient = new ElasticTranslatingHttpClient($responseFactory, [$translator]);
        $sdk = BifrostClient::create($ourHttpClient);

        $request = new SearchRequest();
        $request->setQuery('silverstripe');
        $request->setFacets(['price' => [[
            'type' => 'range',
            'ranges' => [['from' => 0, 'to' => 100], ['from' => 100]],
        ]]]);
        $response = $sdk->searchPost('circleci-main', $request);

        $query = Query::create();
        $query->setQueryString('silverstripe');
        $results = Results::create(200, $query);
        SearchResultsProcessor::singleton()->getProcessedResults($results, $response);

        $facets = $results->getFacets()->toArray();
        $this->assertCount(1, $facets);

        $facet = $facets[0];
        $this->assertSame('price', $facet->getFieldName());
        $this->assertSame('range', $facet->getType());

        $data = $facet->getData()->toArray();
        $this->assertCount(2, $data);
        $this->assertSame(0, $data[0]->getFrom());
        $this->assertSame(100, $data[0]->getTo());
        $this->assertSame(4, $data[0]->getCount());
        $this->assertSame(100, $data[1]->getFrom());
        $this->assertSame(1, $data[1]->getCount());
    }

    /**
     * Configure an index with two text fields and a number field to filter on.
     */
    private function configureFilterFields(): void
    {
        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            'main' => [
                'includeClasses' => [
                    \Page::class => [
                        'fields' => [
                            'title' => true,
                            'category' => true,
                            'rank' => ['options' => ['type' => 'number']],
                        ],
                    ],
                ],
            ],
        ]);
    }

    /**
     * Run the given Bifröst request body through the translator against a mock ES
     * and return the decoded `_search` body we emitted.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function translateAndCapture(array $payload, ?SchemaMapper $schemaMapper = null): array
    {
        $capturedEsRequest = null;
        $mock = new MockHandler([
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'hits' => ['total' => ['value' => 0], 'hits' => []],
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(function (callable $handler) use (&$capturedEsRequest) {
            return function (RequestInterface $request, array $options) use ($handler, &$capturedEsRequest) {
                $capturedEsRequest = $request;

                return $handler($request, $options);
            };
        });

        $elasticClient = new ElasticClient(new GuzzleClient(['handler' => $stack, 'http_errors' => false]));
        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $translator = new SearchTranslator($responseFactory, $elasticClient, $schemaMapper);

        $request = new Request(
            'POST',
            '/api/v1/circleci-main/search',
            ['Content-Type' => 'application/json'],
            (string) json_encode($payload),
        );

        $translator->translate(RequestRoute::fromRequest($request), $request);

        return json_decode((string) $capturedEsRequest->getBody(), true);
    }

}
