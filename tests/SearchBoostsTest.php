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
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forager\Service\IndexConfiguration;
use Silverstripe\Search\Client\Model\Field\Boost;
use Silverstripe\Search\Client\Request\Search\SearchRequest;
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\Exception\ElasticSearchException;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;
use SilverStripe\SearchLocalElastic\Support\SchemaMapper;
use SilverStripe\SearchLocalElastic\Translators\SearchTranslator;

/**
 * Request-to-Elasticsearch coverage for query-time boosts in {@see SearchTranslator}.
 *
 * A Guzzle MockHandler stands in for Elasticsearch and captures the emitted `_search` body,
 * so each case asserts the exact `function_score` the Bifröst `boosts` payload is translated to.
 *
 * @internal
 */
class SearchBoostsTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    private const array BASE_QUERY = ['bool' => ['must' => [['match_all' => []]]]];

    private const array ZERO_SCORE_FUNCTION = ['script_score' => ['script' => ['source' => '0']]];

    /**
     * @return array<string, array{array<string, mixed>, list<array<string, mixed>>, array<string, mixed>}>
     */
    public static function boostsProvider(): array
    {
        $decay = static fn(string $type, string $field, string $center, int|string $scale, float $weight): array => [
            'filter' => ['exists' => ['field' => $field]],
            $type => [$field => ['origin' => $center, 'scale' => $scale]],
            'weight' => $weight,
        ];
        $gauss = static fn(string $field, string $center, int|string $scale, float $weight = 1.0): array => $decay(
            'gauss',
            $field,
            $center,
            $scale,
            $weight,
        );
        $terms = static fn(string $field, array $values, float $weight): array => [
            'filter' => ['terms' => [$field => $values]],
            'weight' => $weight,
        ];
        $numberProximity = static fn(string $center): array => [
            'popularity' => [['type' => 'proximity', 'factor' => 1.0, 'center' => $center, 'function' => 'gaussian']],
        ];
        $datePayload = [
            'published_date' => [
                ['type' => 'proximity', 'factor' => 1.0, 'center' => 'now-7d', 'function' => 'exponential'],
            ],
        ];
        $locationPayload = [
            'location' => [
                ['type' => 'proximity', 'factor' => 10.0, 'center' => '-36.8485,174.7633', 'function' => 'linear'],
            ],
        ];
        $featuredTrue = ['featured' => [['type' => 'value', 'factor' => 5.0, 'value' => ['true']]]];

        return [
            'value boost on a text field matches its keyword sub-field' => [
                $featuredTrue,
                [$terms('featured.keyword', ['true'], 5.0)],
                [],
            ],
            'value boost on a number field uses the field itself' => [
                ['popularity' => [['type' => 'value', 'factor' => 2.0, 'value' => ['4', '5']]]],
                [$terms('popularity', ['4', '5'], 2.0)],
                [],
            ],
            'proximity on number, gaussian, scale is half the centre' => [
                $numberProximity('50000'),
                [$gauss('popularity', '50000', 25000)],
                [],
            ],
            'proximity on number, odd centre truncates' => [
                $numberProximity('79341'),
                [$gauss('popularity', '79341', 39670)],
                [],
            ],
            'proximity on number, negative centre uses its absolute value' => [
                $numberProximity('-300'),
                [$gauss('popularity', '-300', 150)],
                [],
            ],
            'proximity on number, centre 0 floors the scale at 1' => [
                $numberProximity('0'),
                [$gauss('popularity', '0', 1)],
                [],
            ],
            'proximity on number, centre 1 floors the scale at 1' => [
                $numberProximity('1'),
                [$gauss('popularity', '1', 1)],
                [],
            ],
            'proximity on date, relative centre, exponential' => [
                $datePayload,
                [$decay('exp', 'published_date', 'now-7d', '30d', 1.0)],
                [],
            ],
            'proximity on geolocation, linear' => [
                $locationPayload,
                [$decay('linear', 'location', '-36.8485,174.7633', '10km', 10.0)],
                [],
            ],
            'configured type default replaces the built-in rule' => [
                $datePayload,
                [$decay('exp', 'published_date', 'now-7d', '14d', 1.0)],
                ['proximity_scale_defaults' => ['date' => '14d']],
            ],
            'configured type default replaces the number rule' => [
                $numberProximity('50000'),
                [$gauss('popularity', '50000', 500)],
                ['proximity_scale_defaults' => ['number' => 500]],
            ],
            'configured field scale wins over a configured type default' => [
                $numberProximity('50000'),
                [$gauss('popularity', '50000', 10000)],
                ['proximity_scale_defaults' => ['number' => 500], 'proximity_scales' => ['popularity' => 10000]],
            ],
            'configured scale is passed through as given' => [
                $locationPayload,
                [$decay('linear', 'location', '-36.8485,174.7633', '2.5km', 10.0)],
                ['proximity_scales' => ['location' => '2.5km']],
            ],
            'two boosts on one field keep request order' => [
                [
                    'featured' => [
                        ['type' => 'value', 'factor' => 2.0, 'value' => ['news']],
                        ['type' => 'value', 'factor' => 1.0, 'value' => ['events']],
                    ],
                ],
                [$terms('featured.keyword', ['news'], 2.0), $terms('featured.keyword', ['events'], 1.0)],
                [],
            ],
            'boosts across fields' => [
                $featuredTrue + $numberProximity('100'),
                [$terms('featured.keyword', ['true'], 5.0), $gauss('popularity', '100', 50)],
                [],
            ],
            'operation is ignored' => [
                [
                    'featured' => [
                        ['type' => 'value', 'factor' => 5.0, 'value' => ['true'], 'operation' => 'multiply'],
                    ],
                ],
                [$terms('featured.keyword', ['true'], 5.0)],
                [],
            ],
            'factor of zero is kept' => [
                ['featured' => [['type' => 'value', 'factor' => 0.0, 'value' => ['true']]]],
                [$terms('featured.keyword', ['true'], 0.0)],
                [],
            ],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2?: list<string>}>
     */
    public static function malformedBoostsProvider(): array
    {
        return [
            'unknown type' => [
                ['featured' => [['type' => 'bogus', 'factor' => 1.0, 'value' => ['true']]]],
                'featured',
            ],
            'value boost with no value' => [
                ['featured' => [['type' => 'value', 'factor' => 1.0]]],
                'featured',
            ],
            'value boost with an empty value' => [
                ['featured' => [['type' => 'value', 'factor' => 1.0, 'value' => []]]],
                'featured',
            ],
            'proximity boost with no center' => [
                ['popularity' => [['type' => 'proximity', 'factor' => 1.0, 'function' => 'gaussian']]],
                'popularity',
            ],
            'proximity function of cubic' => [
                ['popularity' => [
                    ['type' => 'proximity', 'factor' => 1.0, 'center' => '100', 'function' => 'cubic'],
                ]],
                'popularity',
            ],
            'boosts for a field that is not a list' => [
                ['featured' => 'bogus'],
                'featured',
            ],
            'factor above ten' => [
                ['featured' => [['type' => 'value', 'factor' => 10.5, 'value' => ['true']]]],
                'featured',
            ],
            'negative factor' => [
                ['featured' => [['type' => 'value', 'factor' => -1, 'value' => ['true']]]],
                'featured',
            ],
            'value boost on a geolocation field' => [
                ['location' => [['type' => 'value', 'factor' => 1.0, 'value' => ['-36.8485,174.7633']]]],
                'location',
            ],
            'proximity boost on a number field mapped as keyword' => [
                ['popularity' => [
                    ['type' => 'proximity', 'factor' => 1.0, 'center' => '100', 'function' => 'gaussian'],
                ]],
                'popularity',
                ['popularity'],
            ],
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function noBoostsProvider(): array
    {
        return [
            'boosts key absent' => [[]],
            'boosts empty object' => [['boosts' => new \stdClass()]],
            'boosts with an empty list for a field' => [['boosts' => ['featured' => []]]],
        ];
    }

    /**
     * @param array<string, mixed> $boosts
     * @param list<array<string, mixed>> $expectedFunctions
     * @param array<string, mixed> $config
     */
    #[DataProvider('boostsProvider')]
    public function testBoostsBecomeFunctionScoreFunctions(array $boosts, array $expectedFunctions, array $config): void
    {
        $this->configureFields();
        foreach ($config as $name => $value) {
            Config::modify()->set(SchemaMapper::class, $name, $value);
        }

        $esBody = $this->translateAndCapture(['query' => '', 'boosts' => $boosts]);

        $this->assertSame(['function_score'], array_keys($esBody['query']));
        $this->assertSame(
            ['query', 'functions', 'score_mode', 'boost_mode'],
            array_keys($esBody['query']['function_score']),
        );
        // Only weights are normalised: json_encode drops the `.0` from a whole-number float.
        $this->assertSame(
            [
                'function_score' => [
                    'query' => self::BASE_QUERY,
                    'functions' => [...$expectedFunctions, self::ZERO_SCORE_FUNCTION],
                    'score_mode' => 'sum',
                    'boost_mode' => 'sum',
                ],
            ],
            $this->normaliseWeights($esBody['query']),
        );
    }

    /**
     * @param array<string, mixed> $extra
     */
    #[DataProvider('noBoostsProvider')]
    public function testNoBoostsLeavesTheBodyUnchanged(array $extra): void
    {
        $this->configureFields();

        $baseline = $this->translateAndCapture(['query' => '']);
        $esBody = $this->translateAndCapture(['query' => ''] + $extra);

        $this->assertSame($baseline, $esBody);
        $this->assertSame(self::BASE_QUERY, $esBody['query']);
    }

    public function testFiltersStayInsideTheFunctionScoreQuery(): void
    {
        $this->configureFields();

        $esBody = $this->translateAndCapture([
            'query' => '',
            'filters' => ['all' => [['popularity' => 7]]],
            'boosts' => ['featured' => [['type' => 'value', 'factor' => 5.0, 'value' => ['true']]]],
        ]);

        $this->assertArrayHasKey('function_score', $esBody['query']);
        $this->assertArrayNotHasKey('bool', $esBody['query']);
        $this->assertNotEmpty($esBody['query']['function_score']['query']['bool']['filter']);
    }

    public function testBoostsBuiltWithTheClientSdkAreRecognised(): void
    {
        $this->configureFields();

        $searchRequest = (new SearchRequest(''))
            ->addBoost('featured', (new Boost('value'))->setValue(['true'])->setFactor(5.0))
            ->addBoost(
                'popularity',
                (new Boost('proximity'))->setCenter('50000')->setFunction('gaussian')->setFactor(1.0),
            );

        $esBody = $this->translateAndCapture(json_decode((string) json_encode($searchRequest), true));

        $this->assertSame(
            [
                ['filter' => ['terms' => ['featured.keyword' => ['true']]], 'weight' => 5.0],
                [
                    'filter' => ['exists' => ['field' => 'popularity']],
                    'gauss' => ['popularity' => ['origin' => '50000', 'scale' => 25000]],
                    'weight' => 1.0,
                ],
                self::ZERO_SCORE_FUNCTION,
            ],
            $this->normaliseWeights($esBody['query'])['function_score']['functions'],
        );
    }

    public function testInjectorWiredTranslatorSendsBoosts(): void
    {
        if (!Environment::getEnv('SEARCH_ELASTIC_ENABLED')) {
            $this->markTestSkipped('The translator YAML wiring only loads when SEARCH_ELASTIC_ENABLED is set.');
        }

        $this->configureFields();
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
        Injector::inst()->registerService(
            new ElasticClient(new GuzzleClient(['handler' => $stack, 'http_errors' => false])),
            ElasticClient::class,
        );

        // Drop any cached instance (built with the real client) but keep the YAML spec under test.
        $spec = Injector::inst()->getServiceSpec(SearchTranslator::class);
        $this->assertArrayHasKey('schemaMapper', $spec['constructor'] ?? []);
        Injector::inst()->unregisterNamedObject(SearchTranslator::class);
        Injector::inst()->load([SearchTranslator::class => $spec]);
        $translator = Injector::inst()->get(SearchTranslator::class);
        $request = new Request(
            'POST',
            '/api/v1/circleci-main/search',
            ['Content-Type' => 'application/json'],
            (string) json_encode([
                'query' => '',
                'boosts' => ['featured' => [['type' => 'value', 'factor' => 5.0, 'value' => ['true']]]],
            ]),
        );
        $translator->translate(RequestRoute::fromRequest($request), $request);

        $esBody = json_decode((string) $capturedEsRequest->getBody(), true);
        $this->assertArrayHasKey('function_score', $esBody['query']);
    }

    public function testBoostsWithoutASchemaMapperThrow(): void
    {
        $httpFactory = new HttpFactory();
        $translator = new SearchTranslator(
            new PsrResponseFactory($httpFactory, $httpFactory),
            new ElasticClient(new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([]))])),
        );
        $request = new Request(
            'POST',
            '/api/v1/circleci-main/search',
            ['Content-Type' => 'application/json'],
            (string) json_encode([
                'query' => '',
                'boosts' => ['featured' => [['type' => 'value', 'factor' => 5.0, 'value' => ['true']]]],
            ]),
        );

        $this->expectException(ElasticSearchException::class);
        $this->expectExceptionMessage('Boosts need a schema mapper');

        $translator->translate(RequestRoute::fromRequest($request), $request);
    }

    /**
     * @param array<string, mixed> $boosts
     * @param list<string> $keywordFields
     */
    #[DataProvider('malformedBoostsProvider')]
    public function testMalformedBoostsThrowNamingTheField(
        array $boosts,
        string $field,
        array $keywordFields = [],
    ): void {
        $this->configureFields();
        Config::modify()->set(SchemaMapper::class, 'keyword_fields', $keywordFields);

        $this->expectException(ElasticSearchException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($field, '/') . '/');

        $this->translateAndCapture(['query' => '', 'boosts' => $boosts]);
    }

    /**
     * Cast each function weight in a captured `function_score` query to a float.
     *
     * @param array<string, mixed> $query - the captured ES query
     * @return array<string, mixed> - the query with only the weights normalised
     */
    private function normaliseWeights(array $query): array
    {
        foreach ($query['function_score']['functions'] as $i => $function) {
            if (array_key_exists('weight', $function)) {
                $query['function_score']['functions'][$i]['weight'] = (float) $function['weight'];
            }
        }

        return $query;
    }

    /**
     * Index configuration with one field of each type the boosts apply to.
     */
    private function configureFields(): void
    {
        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            'main' => [
                'includeClasses' => [
                    \Page::class => [
                        'fields' => [
                            'featured' => true,
                            'popularity' => ['options' => ['type' => 'number']],
                            'published_date' => ['options' => ['type' => 'date']],
                            'location' => ['options' => ['type' => 'geolocation']],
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
    private function translateAndCapture(array $payload): array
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
        $schemaMapper = new SchemaMapper(new IndexConfiguration('circleci'));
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
