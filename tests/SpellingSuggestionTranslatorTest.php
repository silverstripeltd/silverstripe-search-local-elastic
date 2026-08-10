<?php

declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\ElasticTranslatingHttpClient;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Translators\SpellingSuggestionTranslator;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Discoverer\Query\Suggestion;
use SilverStripe\Discoverer\Service\Results\Suggestions;
use SilverStripe\DiscovererBifrost\Processors\SpellingSuggestionsProcessor;
use Silverstripe\Search\Client\Client as BifrostClient;
use Silverstripe\Search\Client\Model\SpellingSuggestionRequest;

/**
 * End-to-end proof of the spelling-suggestion seam:
 *
 *   real Bifröst SDK Client  ->  our ElasticTranslatingHttpClient  ->  (mock ES)
 *   ->  our translated Bifröst response  ->  real DiscovererBifrost suggestions
 *   processor
 *
 * Confirms the unchanged Bifrost module accepts our ES-backed
 * SpellingSuggestionResponse and produces the expected discoverer Suggestions,
 * and that the ES `_search` body we emit carries a `phrase` suggester over the
 * `.trigram` sub-field.
 *
 * @internal
 */
class SpellingSuggestionTranslatorTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    public function testSpellingSuggestionIsTranslatedToElasticsearchAndBack(): void
    {
        $capturedEsRequest = null;
        $elasticClient = $this->mockElasticClient([
            'suggest' => [
                'spelling' => [[
                    'text' => 'silverstripe',
                    'offset' => 0,
                    'length' => 12,
                    'options' => [
                        ['text' => 'silverstripe cms', 'score' => 0.9],
                        ['text' => 'silverstripe com', 'score' => 0.4],
                    ],
                ]],
            ],
        ], $capturedEsRequest);

        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $translator = new SpellingSuggestionTranslator($responseFactory, $elasticClient);
        $ourHttpClient = new ElasticTranslatingHttpClient($responseFactory, [$translator]);
        $sdk = BifrostClient::create($ourHttpClient);

        // Issue a Bifröst spelling suggestion exactly as the module would.
        $request = new SpellingSuggestionRequest();
        $request->setQuery('silverstrpe');
        $request->setFields(['title']);
        $request->setSize(3);
        $response = $sdk->spellingSuggestionPost('circleci-main', $request);

        // The SDK decodes our body into a typed SpellingSuggestionResponse.
        $results = $response->getResults();
        $this->assertCount(2, $results);
        $this->assertSame('silverstripe cms', $results[0]->getRaw());
        $this->assertSame('silverstripe com', $results[1]->getRaw());

        // The real DiscovererBifrost processor turns it into Suggestions.
        $suggestions = Suggestions::create(200);
        SpellingSuggestionsProcessor::singleton()->getProcessedSuggestions($suggestions, $response);

        $texts = array_map(
            static fn ($field): mixed => $field->getRaw(),
            $suggestions->getSuggestions(),
        );
        $this->assertSame(['silverstripe cms', 'silverstripe com'], $texts);

        // The ES request we generated is a real _search with a phrase suggester.
        $this->assertNotNull($capturedEsRequest);
        $this->assertSame('POST', $capturedEsRequest->getMethod());
        $this->assertStringContainsString('circleci-main/_search', (string) $capturedEsRequest->getUri());

        $esBody = json_decode((string) $capturedEsRequest->getBody(), true);
        $this->assertSame('silverstrpe', $esBody['suggest']['text']);
        $this->assertSame('title.trigram', $esBody['suggest']['spelling']['phrase']['field']);
        $this->assertSame(3, $esBody['suggest']['spelling']['phrase']['size']);
        $this->assertSame(0, $esBody['size']);
    }

    /**
     * @param array<string, mixed> $esSuggest
     * @param list<string> $expectedTexts
     */
    #[DataProvider('provideEsResponses')]
    public function testEsSuggestOptionsMapToResults(array $esSuggest, array $expectedTexts): void
    {
        $capturedEsRequest = null;
        $elasticClient = $this->mockElasticClient($esSuggest, $capturedEsRequest);

        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $translator = new SpellingSuggestionTranslator($responseFactory, $elasticClient);
        $ourHttpClient = new ElasticTranslatingHttpClient($responseFactory, [$translator]);
        $sdk = BifrostClient::create($ourHttpClient);

        $request = new SpellingSuggestionRequest();
        $request->setQuery('helo');
        $request->setFields(['title']);
        $response = $sdk->spellingSuggestionPost('circleci-main', $request);

        $texts = array_map(
            static fn ($field): mixed => $field->getRaw(),
            $response->getResults(),
        );
        $this->assertSame($expectedTexts, $texts);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function provideEsResponses(): array
    {
        return [
            'single option' => [
                ['suggest' => ['spelling' => [['options' => [['text' => 'hello']]]]]],
                ['hello'],
            ],
            'no options' => [
                ['suggest' => ['spelling' => [['options' => []]]]],
                [],
            ],
            'empty suggest block' => [
                ['suggest' => ['spelling' => []]],
                [],
            ],
            'missing suggest block' => [
                ['took' => 1],
                [],
            ],
        ];
    }

    /**
     * Build an ElasticClient backed by a Guzzle MockHandler returning $esResponse,
     * capturing the outgoing ES request in $captured.
     *
     * @param array<string, mixed> $esResponse
     */
    private function mockElasticClient(array $esResponse, mixed &$captured): ElasticClient
    {
        $mock = new MockHandler([
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode($esResponse)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(function (callable $handler) use (&$captured) {
            return function ($request, array $options) use ($handler, &$captured) {
                $captured = $request;

                return $handler($request, $options);
            };
        });

        return new ElasticClient(new GuzzleClient(['handler' => $stack, 'http_errors' => false]));
    }

}
