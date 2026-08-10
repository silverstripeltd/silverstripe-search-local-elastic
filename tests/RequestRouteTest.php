<?php

declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Tests;

use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;
use SilverStripe\SearchLocalElastic\Operation;
use SilverStripe\Dev\SapphireTest;

/**
 * @internal
 */
class RequestRouteTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    /**
     * @return array<string, array{0: string, 1: string, 2: Operation, 3: string|null, 4: string|null}>
     */
    public static function provideRoutes(): array
    {
        return [
            'search' => ['POST', '/api/v1/circleci-main/search', Operation::Search, 'circleci-main', null],
            'search without prefix' => ['POST', '/circleci-main/search', Operation::Search, 'circleci-main', null],
            'engines create' => ['POST', '/api/v1/engines', Operation::EnginesCreate, null, null],
            'schema update' => ['POST', '/api/v1/eng-main/schema', Operation::SchemaUpdate, 'eng-main', null],
            'schema get' => ['GET', '/api/v1/eng-main/schema', Operation::SchemaGet, 'eng-main', null],
            'documents add' => ['POST', '/api/v1/eng-main/documents', Operation::DocumentsAdd, 'eng-main', null],
            'documents delete' => ['DELETE', '/api/v1/eng-main/documents', Operation::DocumentsDelete, 'eng-main', null],
            'documents list' => ['POST', '/api/v1/eng-main/documents/list', Operation::DocumentsList, 'eng-main', null],
            'query suggestion' => ['POST', '/api/v1/eng-main/query_suggestion', Operation::QuerySuggestion, 'eng-main', null],
            'spelling suggestion' => ['POST', '/api/v1/eng-main/spelling_suggestion', Operation::SpellingSuggestion, 'eng-main', null],
            'synonyms list' => ['GET', '/api/v1/eng-main/synonyms', Operation::SynonymsList, 'eng-main', null],
            'synonyms create' => ['POST', '/api/v1/eng-main/synonyms', Operation::SynonymsCreate, 'eng-main', null],
            'synonym update' => ['PUT', '/api/v1/eng-main/synonyms/rule-1', Operation::SynonymUpdate, 'eng-main', 'rule-1'],
            'synonym delete' => ['DELETE', '/api/v1/eng-main/synonyms/rule-1', Operation::SynonymDelete, 'eng-main', 'rule-1'],
            'unknown resource' => ['GET', '/api/v1/eng-main/nope', Operation::Unknown, 'eng-main', null],
        ];
    }

    #[DataProvider('provideRoutes')]
    public function testResolvesRoute(
        string $method,
        string $path,
        Operation $expectedOperation,
        ?string $expectedEngine,
        ?string $expectedSynonymId,
    ): void {
        $route = RequestRoute::fromRequest(new Request($method, $path));

        $this->assertSame($expectedOperation, $route->getOperation());
        $this->assertSame($expectedEngine, $route->getEngine());
        $this->assertSame($expectedSynonymId, $route->getSynonymId());
    }

}
