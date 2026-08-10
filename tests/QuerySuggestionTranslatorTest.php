<?php

declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\ElasticTranslatingHttpClient;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Translators\QuerySuggestionTranslator;
use SilverStripe\Dev\SapphireTest;
use Silverstripe\Search\Client\Client as BifrostClient;
use Silverstripe\Search\Client\Model\QuerySuggestionRequest;

/**
 * End-to-end proof of the query-suggestion (autocomplete) seam:
 *
 *   real Bifröst SDK Client  ->  our ElasticTranslatingHttpClient  ->  (mock ES)
 *   ->  our translated Bifröst response  ->  real SDK QuerySuggestionResponse Model
 *
 * If this passes, the unchanged Bifrost module can drive autocomplete against our
 * ES-backed translator and get correctly decoded suggestions.
 *
 * @internal
 */
class QuerySuggestionTranslatorTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    public function testQuerySuggestionIsTranslatedToBoolPrefixAndBack(): void
    {
        $capturedEsRequest = null;
        $elasticClient = $this->mockElasticClient([
            'hits' => [
                'hits' => [
                    ['_source' => ['title' => 'Silverstripe CMS']],
                    ['_source' => ['title' => 'Silverstripe Cloud']],
                    // Duplicate value must be de-duplicated.
                    ['_source' => ['title' => 'Silverstripe CMS']],
                ],
            ],
        ], $capturedEsRequest);

        $sdk = $this->makeSdk($elasticClient);

        $request = new QuerySuggestionRequest();
        $request->setQuery('silver');
        $request->setFields(['title']);

        $response = $sdk->querySuggestionPost('circleci-main', $request);

        // The SDK decodes our body into the typed QuerySuggestionResponse Model.
        $raws = array_map(static fn ($value): string => $value->getRaw(), $response->getResults());
        $this->assertSame(['Silverstripe CMS', 'Silverstripe Cloud'], $raws);

        // The ES request we generated is a bool_prefix multi_match over `.suggest`.
        $this->assertNotNull($capturedEsRequest);
        $this->assertSame('POST', $capturedEsRequest->getMethod());
        $this->assertStringContainsString('circleci-main/_search', (string) $capturedEsRequest->getUri());

        $esBody = json_decode((string) $capturedEsRequest->getBody(), true);
        $multiMatch = $esBody['query']['multi_match'];
        $this->assertSame('silver', $multiMatch['query']);
        $this->assertSame('bool_prefix', $multiMatch['type']);
        $this->assertSame(
            ['title.suggest', 'title.suggest._2gram', 'title.suggest._3gram'],
            $multiMatch['fields'],
        );
        $this->assertSame(['title'], $esBody['_source']);
    }

    public function testRequestedSizeIsForwardedToElasticsearchAndCapsResults(): void
    {
        $capturedEsRequest = null;
        $elasticClient = $this->mockElasticClient([
            'hits' => [
                'hits' => [
                    ['_source' => ['title' => 'One']],
                    ['_source' => ['title' => 'Two']],
                    ['_source' => ['title' => 'Three']],
                ],
            ],
        ], $capturedEsRequest);

        $sdk = $this->makeSdk($elasticClient);

        $request = new QuerySuggestionRequest();
        $request->setQuery('t');
        $request->setFields(['title']);
        $request->setSize(2);

        $response = $sdk->querySuggestionPost('circleci-main', $request);

        $esBody = json_decode((string) $capturedEsRequest->getBody(), true);
        $this->assertSame(2, $esBody['size']);

        $raws = array_map(static fn ($value): string => $value->getRaw(), $response->getResults());
        $this->assertSame(['One', 'Two'], $raws);
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function emptyResultProvider(): array
    {
        return [
            'empty query short-circuits' => ['', ['title']],
            'no fields short-circuits' => ['silver', []],
        ];
    }

    /**
     * @param list<string>|array<mixed> $fields
     */
    #[DataProvider('emptyResultProvider')]
    public function testEmptyInputsReturnNoSuggestions(string $query, array $fields): void
    {
        $capturedEsRequest = null;
        $elasticClient = $this->mockElasticClient(['hits' => ['hits' => []]], $capturedEsRequest);

        $sdk = $this->makeSdk($elasticClient);

        $request = new QuerySuggestionRequest();
        $request->setQuery($query);
        $request->setFields($fields);

        $response = $sdk->querySuggestionPost('circleci-main', $request);

        $this->assertSame([], $response->getResults());
    }

    /**
     * Build an ElasticClient backed by a Guzzle MockHandler returning $esBody, and
     * capture the outgoing ES request into $capturedEsRequest.
     *
     * @param array<string, mixed> $esBody
     */
    private function mockElasticClient(array $esBody, ?RequestInterface &$capturedEsRequest): ElasticClient
    {
        $mock = new MockHandler([
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode($esBody)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(function (callable $handler) use (&$capturedEsRequest) {
            return function ($request, array $options) use ($handler, &$capturedEsRequest) {
                $capturedEsRequest = $request;

                return $handler($request, $options);
            };
        });

        return new ElasticClient(new GuzzleClient(['handler' => $stack, 'http_errors' => false]));
    }

    private function makeSdk(ElasticClient $elasticClient): BifrostClient
    {
        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $translator = new QuerySuggestionTranslator($responseFactory, $elasticClient);
        $ourHttpClient = new ElasticTranslatingHttpClient($responseFactory, [$translator]);

        return BifrostClient::create($ourHttpClient);
    }

}
