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
use SilverStripe\SearchLocalElastic\Translators\SynonymsTranslator;
use SilverStripe\Dev\SapphireTest;
use Silverstripe\Search\Client\Client as BifrostClient;
use Silverstripe\Search\Client\Model\SynonymRuleRequest;

/**
 * Drives the real Bifröst SDK Client through our {@see SynonymsTranslator} against
 * a mocked Elasticsearch (Guzzle `MockHandler`), asserting both the ES `_synonyms`
 * calls we emit and that the SDK deserialises our translated response into its
 * target Model (`SynonymRule`, `SynonymRule[]`, `ResponseSuccess`).
 *
 * @internal
 */
class SynonymsTranslatorTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    private const string ENGINE = 'circleci-main';

    /**
     * @var array<int, \Psr\Http\Message\RequestInterface>
     */
    private array $capturedEsRequests = [];

    public function testListSynonymsEmitsGetSetAndReturnsRuleArray(): void
    {
        $sdk = $this->sdkWith([
            $this->esResponse([
                'count' => 2,
                'synonyms_set' => [
                    ['id' => 'rule-1', 'synonyms' => 'pc, computer'],
                    ['id' => 'rule-2', 'synonyms' => 'js => javascript'],
                ],
            ]),
        ]);

        $response = $sdk->synonymRulesGet(self::ENGINE);

        // SDK decoded our body into SynonymRule[].
        $this->assertCount(2, $response);
        $this->assertSame('rule-1', $response[0]->getId());
        $this->assertSame('pc, computer', $response[0]->getSynonyms());
        $this->assertSame('rule-2', $response[1]->getId());
        $this->assertSame('js => javascript', $response[1]->getSynonyms());

        $get = $this->capturedEsRequests[0];
        $this->assertSame('GET', $get->getMethod());
        $this->assertStringContainsString('_synonyms/circleci-main', (string) $get->getUri());
    }

    public function testCreateSynonymPutsRuleWithGeneratedIdAndEchoesRule(): void
    {
        $sdk = $this->sdkWith([
            $this->esResponse(['result' => 'created']),
        ]);

        $request = new SynonymRuleRequest();
        $request->setSynonyms('ipod, i-pod, i pod');

        $response = $sdk->synonymRulePost(self::ENGINE, $request);

        // SDK decoded our body into a SynonymRule with a (generated) id.
        $this->assertNotSame('', $response->getId());
        $this->assertSame('ipod, i-pod, i pod', $response->getSynonyms());

        $put = $this->capturedEsRequests[0];
        $this->assertSame('PUT', $put->getMethod());
        $uri = (string) $put->getUri();
        $this->assertStringContainsString('_synonyms/circleci-main/', $uri);

        // The generated rule id echoed in the response matches the ES PUT path.
        $this->assertStringEndsWith('/' . $response->getId(), $uri);

        $body = json_decode((string) $put->getBody(), true);
        $this->assertSame('ipod, i-pod, i pod', $body['synonyms']);
    }

    public function testCreateBootstrapsSetWhenSetMissing(): void
    {
        // ES rejects the per-rule PUT with 404 until the set exists; the translator
        // must then bootstrap the set with a whole-set PUT.
        $sdk = $this->sdkWith([
            new GuzzleResponse(404, ['Content-Type' => 'application/json'], (string) json_encode([
                'error' => ['type' => 'resource_not_found_exception', 'reason' => 'synonyms set not found'],
            ])),
            $this->esResponse(['result' => 'created']),
        ]);

        $request = new SynonymRuleRequest();
        $request->setSynonyms('cms, content management system');

        $response = $sdk->synonymRulePost(self::ENGINE, $request);

        $this->assertNotSame('', $response->getId());
        $this->assertSame('cms, content management system', $response->getSynonyms());

        // First call: per-rule PUT (404). Second call: whole-set bootstrap PUT.
        $this->assertCount(2, $this->capturedEsRequests);
        $this->assertSame('PUT', $this->capturedEsRequests[0]->getMethod());
        $this->assertStringContainsString('_synonyms/circleci-main/', (string) $this->capturedEsRequests[0]->getUri());

        $setPut = $this->capturedEsRequests[1];
        $this->assertSame('PUT', $setPut->getMethod());
        $this->assertStringEndsWith('_synonyms/circleci-main', (string) $setPut->getUri());

        $body = json_decode((string) $setPut->getBody(), true);
        $this->assertSame($response->getId(), $body['synonyms_set'][0]['id']);
        $this->assertSame('cms, content management system', $body['synonyms_set'][0]['synonyms']);
    }

    public function testGetSynonymEmitsGetRuleAndReturnsRule(): void
    {
        $sdk = $this->sdkWith([
            $this->esResponse(['id' => 'rule-42', 'synonyms' => 'pc => personal computer']),
        ]);

        $response = $sdk->synonymRuleGet('rule-42', self::ENGINE);

        $this->assertSame('rule-42', $response->getId());
        $this->assertSame('pc => personal computer', $response->getSynonyms());

        $get = $this->capturedEsRequests[0];
        $this->assertSame('GET', $get->getMethod());
        $this->assertStringContainsString('_synonyms/circleci-main/rule-42', (string) $get->getUri());
    }

    public function testUpdateSynonymPutsRuleAtGivenIdAndEchoesRule(): void
    {
        $sdk = $this->sdkWith([
            $this->esResponse(['result' => 'updated']),
        ]);

        $request = new SynonymRuleRequest();
        $request->setSynonyms('car, automobile');

        $response = $sdk->synonymRulePut('rule-7', self::ENGINE, $request);

        $this->assertSame('rule-7', $response->getId());
        $this->assertSame('car, automobile', $response->getSynonyms());

        $put = $this->capturedEsRequests[0];
        $this->assertSame('PUT', $put->getMethod());
        $this->assertStringContainsString('_synonyms/circleci-main/rule-7', (string) $put->getUri());

        $body = json_decode((string) $put->getBody(), true);
        $this->assertSame('car, automobile', $body['synonyms']);
    }

    public function testDeleteSynonymEmitsDeleteRuleAndReturnsSuccess(): void
    {
        $sdk = $this->sdkWith([
            $this->esResponse(['acknowledged' => true]),
        ]);

        $response = $sdk->synonymRuleDelete('rule-9', self::ENGINE);

        // SDK decoded our body into ResponseSuccess {success:true}.
        $this->assertTrue($response->getSuccess());

        $delete = $this->capturedEsRequests[0];
        $this->assertSame('DELETE', $delete->getMethod());
        $this->assertStringContainsString('_synonyms/circleci-main/rule-9', (string) $delete->getUri());
    }

    public function testEmptySetListReturnsEmptyRuleArray(): void
    {
        $sdk = $this->sdkWith([
            $this->esResponse(['count' => 0, 'synonyms_set' => []]),
        ]);

        $response = $sdk->synonymRulesGet(self::ENGINE);

        $this->assertCount(0, $response);
    }

    #[DataProvider('methodPathProvider')]
    public function testEmittedEsMethodAndPathPerOperation(string $verb, string $expectedPathSuffix): void
    {
        // A single canned ES response is enough — we only assert the emitted call.
        $sdk = $this->sdkWith([
            $this->esResponse(['id' => 'rule-1', 'synonyms' => 'a, b', 'acknowledged' => true]),
        ]);

        match ($verb) {
            'get' => $sdk->synonymRuleGet('rule-1', self::ENGINE),
            'delete' => $sdk->synonymRuleDelete('rule-1', self::ENGINE),
            default => $sdk->synonymRulesGet(self::ENGINE),
        };

        $request = $this->capturedEsRequests[0];
        $this->assertStringContainsString($expectedPathSuffix, (string) $request->getUri());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function methodPathProvider(): array
    {
        return [
            'list -> set path' => ['list', '_synonyms/circleci-main'],
            'get -> rule path' => ['get', '_synonyms/circleci-main/rule-1'],
            'delete -> rule path' => ['delete', '_synonyms/circleci-main/rule-1'],
        ];
    }

    /**
     * Build a real Bifröst SDK client whose transport is our translator, backed by
     * a Guzzle MockHandler queued with the given ES responses (in call order).
     *
     * @param GuzzleResponse[] $esResponses
     */
    private function sdkWith(array $esResponses): BifrostClient
    {
        $this->capturedEsRequests = [];
        $mock = new MockHandler($esResponses);
        $stack = HandlerStack::create($mock);
        $stack->push(function (callable $handler) {
            return function ($request, array $options) use ($handler) {
                $this->capturedEsRequests[] = $request;

                return $handler($request, $options);
            };
        });

        $elasticClient = new ElasticClient(new GuzzleClient(['handler' => $stack, 'http_errors' => false]));
        $httpFactory = new HttpFactory();
        $responseFactory = new PsrResponseFactory($httpFactory, $httpFactory);
        $translator = new SynonymsTranslator($responseFactory, $elasticClient);
        $ourHttpClient = new ElasticTranslatingHttpClient($responseFactory, [$translator]);

        return BifrostClient::create($ourHttpClient);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function esResponse(array $body): GuzzleResponse
    {
        return new GuzzleResponse(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

}
