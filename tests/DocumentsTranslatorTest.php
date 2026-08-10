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
use SilverStripe\SearchLocalElastic\Translators\DocumentsTranslator;
use SilverStripe\Dev\SapphireTest;
use Silverstripe\Search\Client\Client as BifrostClient;
use Silverstripe\Search\Client\Model\DocumentListRequest;
use Silverstripe\Search\Client\Model\PaginationNoTotals;

/**
 * Drives the real Bifröst SDK Client through our {@see DocumentsTranslator} against
 * a mocked Elasticsearch (Guzzle `MockHandler`), asserting both the ES request we
 * emit and that the SDK deserialises our translated response into its target Model.
 *
 * @internal
 */
class DocumentsTranslatorTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    /**
     * @var array<int, \Psr\Http\Message\RequestInterface>
     */
    private array $capturedEsRequests = [];

    public function testAddDocumentsEmitsBulkIndexThenRefreshAndReturnsIds(): void
    {
        $sdk = $this->sdkWith([
            $this->esResponse(['items' => [['index' => ['status' => 201]], ['index' => ['status' => 201]]]]),
            $this->esResponse(['_shards' => ['successful' => 1]]),
        ]);

        $response = $sdk->documentsPost('circleci-main', [
            ['id' => 'Page-1', 'title' => 'First', 'source_class' => 'Page'],
            ['id' => 'Page-2', 'title' => 'Second', 'source_class' => 'Page'],
        ]);

        // SDK decoded our body into DocumentPostPatchResponse[] keyed by id.
        $this->assertCount(2, $response);
        $this->assertSame('Page-1', $response[0]->getId());
        $this->assertSame('Page-2', $response[1]->getId());

        // First ES call is the bulk; second is the refresh.
        $this->assertCount(2, $this->capturedEsRequests);
        [$bulk, $refresh] = $this->capturedEsRequests;

        $this->assertSame('POST', $bulk->getMethod());
        $this->assertStringContainsString('circleci-main/_bulk', (string) $bulk->getUri());
        $lines = $this->ndjson($bulk);
        $this->assertSame(['index' => ['_index' => 'circleci-main', '_id' => 'Page-1']], $lines[0]);
        $this->assertSame(['id' => 'Page-1', 'title' => 'First', 'source_class' => 'Page'], $lines[1]);
        $this->assertSame(['index' => ['_index' => 'circleci-main', '_id' => 'Page-2']], $lines[2]);

        $this->assertSame('POST', $refresh->getMethod());
        $this->assertStringContainsString('circleci-main/_refresh', (string) $refresh->getUri());
    }

    public function testPatchDocumentsEmitsBulkUpdateWithDoc(): void
    {
        $sdk = $this->sdkWith([
            $this->esResponse(['items' => [['update' => ['status' => 200]]]]),
            $this->esResponse([]),
        ]);

        $response = $sdk->documentsPatch('circleci-main', [
            ['id' => 'Page-1', 'title' => 'Updated'],
        ]);

        $this->assertCount(1, $response);
        $this->assertSame('Page-1', $response[0]->getId());

        $lines = $this->ndjson($this->capturedEsRequests[0]);
        $this->assertSame(['update' => ['_index' => 'circleci-main', '_id' => 'Page-1']], $lines[0]);
        $this->assertSame(['doc' => ['id' => 'Page-1', 'title' => 'Updated']], $lines[1]);
    }

    public function testDeleteDocumentsEmitsBulkDeleteAndReturnsDeletedFlags(): void
    {
        $sdk = $this->sdkWith([
            $this->esResponse(['items' => [['delete' => ['status' => 200]], ['delete' => ['status' => 200]]]]),
            $this->esResponse([]),
        ]);

        $response = $sdk->documentsDelete('circleci-main', ['Page-1', 'Page-2']);

        $this->assertCount(2, $response);
        $this->assertSame('Page-1', $response[0]->getId());
        $this->assertTrue($response[0]->getDeleted());
        $this->assertTrue($response[1]->getDeleted());

        $lines = $this->ndjson($this->capturedEsRequests[0]);
        $this->assertSame(['delete' => ['_index' => 'circleci-main', '_id' => 'Page-1']], $lines[0]);
        $this->assertSame(['delete' => ['_index' => 'circleci-main', '_id' => 'Page-2']], $lines[1]);
        $this->assertStringContainsString('circleci-main/_refresh', (string) $this->capturedEsRequests[1]->getUri());
    }

    public function testListDocumentsEmitsMatchAllSearchAndMapsPaginationAndResults(): void
    {
        $sdk = $this->sdkWith([
            $this->esResponse([
                'hits' => [
                    'total' => ['value' => 3],
                    'hits' => [
                        ['_id' => 'Page-1', '_source' => ['id' => 'Page-1', 'title' => 'First']],
                        ['_id' => 'Page-2', '_source' => ['id' => 'Page-2', 'title' => 'Second']],
                    ],
                ],
            ]),
        ]);

        $pagination = new PaginationNoTotals();
        $pagination->setSize(2);
        $pagination->setCurrent(1);
        $request = new DocumentListRequest();
        $request->setPage($pagination);

        $response = $sdk->documentsListPost('circleci-main', $request);

        // DocumentListResponse: meta pagination + results.
        $this->assertSame(3, $response->getMeta()->getPage()->getTotalResults());
        $this->assertSame(2, $response->getMeta()->getPage()->getTotalPages());
        $this->assertSame(1, $response->getMeta()->getPage()->getCurrent());
        $this->assertCount(2, $response->getResults());
        $this->assertSame('First', $response->getResults()[0]['title']);
        $this->assertSame('Page-1', $response->getResults()[0]['id']);

        $search = $this->capturedEsRequests[0];
        $this->assertStringContainsString('circleci-main/_search', (string) $search->getUri());
        $body = json_decode((string) $search->getBody(), true);
        $this->assertSame(0, $body['from']);
        $this->assertSame(2, $body['size']);
        $this->assertArrayHasKey('match_all', $body['query']);
    }

    public function testGetDocumentsEmitsMgetAndReturnsResultsForFoundDocs(): void
    {
        $sdk = $this->sdkWith([
            $this->esResponse([
                'docs' => [
                    ['_id' => 'Page-1', 'found' => true, '_source' => ['id' => 'Page-1', 'title' => 'First']],
                    ['_id' => 'missing', 'found' => false],
                ],
            ]),
        ]);

        $response = $sdk->documentsGet('circleci-main', ['Page-1', 'missing']);

        // documentsGet returns a stdClass; only found docs are mapped into results.
        $decoded = json_decode((string) json_encode($response), true);
        $this->assertCount(1, $decoded['results']);
        $this->assertSame('Page-1', $decoded['results'][0]['id']);

        $mget = $this->capturedEsRequests[0];
        $this->assertStringContainsString('circleci-main/_mget', (string) $mget->getUri());
        $body = json_decode((string) $mget->getBody(), true);
        $this->assertSame(['Page-1', 'missing'], $body['ids']);
    }

    #[DataProvider('paginationProvider')]
    public function testListPaginationMapsToFromAndSize(int $current, int $size, int $expectedFrom): void
    {
        $sdk = $this->sdkWith([
            $this->esResponse(['hits' => ['total' => ['value' => 0], 'hits' => []]]),
        ]);

        $pagination = new PaginationNoTotals();
        $pagination->setSize($size);
        $pagination->setCurrent($current);
        $request = new DocumentListRequest();
        $request->setPage($pagination);

        $sdk->documentsListPost('circleci-main', $request);

        $body = json_decode((string) $this->capturedEsRequests[0]->getBody(), true);
        $this->assertSame($expectedFrom, $body['from']);
        $this->assertSame($size, $body['size']);
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: int}>
     */
    public static function paginationProvider(): array
    {
        return [
            'first page' => [1, 10, 0],
            'second page' => [2, 10, 10],
            'third page small size' => [3, 5, 10],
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
        $translator = new DocumentsTranslator($responseFactory, $elasticClient);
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

    /**
     * Decode an NDJSON `_bulk` request body into an ordered list of decoded lines.
     *
     * @return list<array<string, mixed>>
     */
    private function ndjson(RequestInterface $request): array
    {
        $raw = trim((string) $request->getBody());
        $lines = [];

        foreach (explode("\n", $raw) as $line) {
            if ($line !== '') {
                $lines[] = json_decode($line, true);
            }
        }

        return $lines;
    }

}
