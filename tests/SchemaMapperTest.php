<?php

declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Tests;

use SilverStripe\SearchLocalElastic\Support\SchemaMapper;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forager\Service\IndexConfiguration;
use SilverStripe\SearchLocalElastic\Exception\ElasticSearchException;

/**
 * Asserts the ES index definition {@see SchemaMapper} produces for each field type
 * (text/date/number, plus a project-configured `keyword_fields` entry) and that the
 * trigram shingle analyzer is wired into the index settings.
 *
 * @internal
 */
class SchemaMapperTest extends SapphireTest
{

    // phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
    protected $usesDatabase = false;
    // phpcs:enable

    private const string SUFFIX = 'main';

    protected function setUp(): void
    {
        parent::setUp();

        // A minimal single-class index configuration exercising each mapped type.
        Config::modify()->set(IndexConfiguration::class, 'indexes', [
            self::SUFFIX => [
                'includeClasses' => [
                    \Page::class => [
                        'fields' => [
                            'title' => true,
                            'created' => ['options' => ['type' => 'date']],
                            'rank' => ['options' => ['type' => 'number']],
                            'category' => true,
                            'place' => ['options' => ['type' => 'geolocation']],
                        ],
                    ],
                ],
            ],
        ]);
    }

    private function mapper(): SchemaMapper
    {
        // A real IndexConfiguration with a fixed prefix so environmentizeIndex is
        // deterministic (circleci-main), avoiding reliance on env vars.
        return new SchemaMapper(new IndexConfiguration('circleci'));
    }

    public function testTextFieldGetsSubFields(): void
    {
        $properties = $this->mapper()->indexDefinition(self::SUFFIX)['mappings']['properties'];

        $this->assertSame('text', $properties['title']['type']);
        $this->assertSame('keyword', $properties['title']['fields']['keyword']['type']);
        $this->assertSame(256, $properties['title']['fields']['keyword']['ignore_above']);
        $this->assertSame('search_as_you_type', $properties['title']['fields']['suggest']['type']);
        $this->assertSame('text', $properties['title']['fields']['trigram']['type']);
        $this->assertSame('trigram', $properties['title']['fields']['trigram']['analyzer']);
    }

    public function testConfiguredKeywordIgnoreAboveReachesTheKeywordSubField(): void
    {
        Config::modify()->set(SchemaMapper::class, 'keyword_ignore_above', 8100);

        $properties = $this->mapper()->indexDefinition(self::SUFFIX)['mappings']['properties'];

        $this->assertSame(8100, $properties['title']['fields']['keyword']['ignore_above']);
    }

    public function testDateAndNumberFields(): void
    {
        $properties = $this->mapper()->indexDefinition(self::SUFFIX)['mappings']['properties'];

        $this->assertSame(['type' => 'date'], $properties['created']);
        $this->assertSame(['type' => 'double'], $properties['rank']);
    }

    public function testConfiguredKeywordFieldIsMappedAsKeyword(): void
    {
        // The module hardcodes no field names; a project opts a field into `keyword`.
        Config::modify()->set(SchemaMapper::class, 'keyword_fields', ['category']);

        $properties = $this->mapper()->indexDefinition(self::SUFFIX)['mappings']['properties'];

        $this->assertSame(['type' => 'keyword'], $properties['category']);
        // A field NOT listed stays an analysed text field with sub-fields.
        $this->assertSame('text', $properties['title']['type']);
    }

    public function testExactMatchFieldUsesTheKeywordSubFieldOfTextFieldsOnly(): void
    {
        Config::modify()->set(SchemaMapper::class, 'keyword_fields', ['category']);
        $mapper = $this->mapper();

        $this->assertSame('title.keyword', $mapper->exactMatchField('circleci-main', 'title'));
        $this->assertSame('created', $mapper->exactMatchField('circleci-main', 'created'));
        $this->assertSame('rank', $mapper->exactMatchField('circleci-main', 'rank'));
        $this->assertSame('category', $mapper->exactMatchField('circleci-main', 'category'));
    }

    public function testExactMatchFieldLeavesUnknownFieldsAndEnginesUnchanged(): void
    {
        $mapper = $this->mapper();

        $this->assertSame('_score', $mapper->exactMatchField('circleci-main', '_score'));
        $this->assertSame('title', $mapper->exactMatchField('other-main', 'title'));
    }

    public function testAggregatableFieldUsesTheKeywordSubFieldOfTextAndUnknownFieldsOnly(): void
    {
        Config::modify()->set(SchemaMapper::class, 'keyword_fields', ['category']);
        $mapper = $this->mapper();

        $this->assertSame('title.keyword', $mapper->aggregatableField('circleci-main', 'title'));
        $this->assertSame('rank', $mapper->aggregatableField('circleci-main', 'rank'));
        $this->assertSame('created', $mapper->aggregatableField('circleci-main', 'created'));
        $this->assertSame('category', $mapper->aggregatableField('circleci-main', 'category'));
        $this->assertSame('unknown.keyword', $mapper->aggregatableField('circleci-main', 'unknown'));
        $this->assertSame('title.keyword', $mapper->aggregatableField('other-main', 'title'));
    }

    public function testFieldsAreTextByDefaultWhenNoKeywordFieldsConfigured(): void
    {
        $properties = $this->mapper()->indexDefinition(self::SUFFIX)['mappings']['properties'];

        // No keyword_fields configured => even an identity-looking field is text.
        $this->assertSame('text', $properties['category']['type']);
    }

    public function testTrigramAnalyzerIsConfigured(): void
    {
        $settings = $this->mapper()->indexDefinition(self::SUFFIX)['settings'];

        $this->assertSame('shingle', $settings['analysis']['filter']['trigram']['type']);
        $this->assertSame(2, $settings['analysis']['filter']['trigram']['min_shingle_size']);
        $this->assertSame(3, $settings['analysis']['filter']['trigram']['max_shingle_size']);
        $this->assertSame('custom', $settings['analysis']['analyzer']['trigram']['type']);
        $this->assertSame('standard', $settings['analysis']['analyzer']['trigram']['tokenizer']);
        $this->assertSame(['lowercase', 'asciifolding', 'trigram'], $settings['analysis']['analyzer']['trigram']['filter']);
    }

    public function testDefaultAnalyzerFoldsAccents(): void
    {
        $settings = $this->mapper()->indexDefinition(self::SUFFIX)['settings'];

        $this->assertSame(
            ['type' => 'custom', 'tokenizer' => 'standard', 'filter' => ['lowercase', 'asciifolding']],
            $settings['analysis']['analyzer']['default'],
        );
    }

    public function testResolveSuffixMatchesEnvironmentisedEngineCaseInsensitively(): void
    {
        $mapper = $this->mapper();

        $this->assertSame(self::SUFFIX, $mapper->resolveSuffix('circleci-main'));
        $this->assertSame(self::SUFFIX, $mapper->resolveSuffix('CircleCI-Main'));
        $this->assertNull($mapper->resolveSuffix('circleci-nope'));
    }

    public function testProximityScaleUsesTheFieldConfigFirst(): void
    {
        Config::modify()->set(SchemaMapper::class, 'proximity_scales', ['rank' => 7500]);
        Config::modify()->set(SchemaMapper::class, 'proximity_scale_defaults', ['number' => 500]);

        $this->assertSame(7500, $this->mapper()->proximityScale('circleci-main', 'rank', '100'));
    }

    public function testProximityScaleUsesTheTypeConfigWhenTheFieldHasNone(): void
    {
        Config::modify()->set(SchemaMapper::class, 'proximity_scale_defaults', ['date' => '14d']);

        $this->assertSame('14d', $this->mapper()->proximityScale('circleci-main', 'created', 'now-7d'));
        $this->assertSame(50, $this->mapper()->proximityScale('circleci-main', 'rank', '100'));
    }

    public function testProximityScaleFallsBackToTheBuiltInRuleForEachType(): void
    {
        $mapper = $this->mapper();

        $this->assertSame(25000, $mapper->proximityScale('circleci-main', 'rank', '50000'));
        $this->assertSame('30d', $mapper->proximityScale('circleci-main', 'created', 'now-7d'));
        $this->assertSame('10km', $mapper->proximityScale('circleci-main', 'place', '-36.8,174.7'));
    }

    public function testProximityScaleNumberRuleFloorsTruncatesAndIgnoresSign(): void
    {
        $mapper = $this->mapper();

        $this->assertSame(1, $mapper->proximityScale('circleci-main', 'rank', '0'));
        $this->assertSame(1, $mapper->proximityScale('circleci-main', 'rank', '1'));
        $this->assertSame(39670, $mapper->proximityScale('circleci-main', 'rank', '79341'));
        $this->assertSame(150, $mapper->proximityScale('circleci-main', 'rank', '-300'));
    }

    public function testProximityScaleRejectsUnsuitableFieldsAndCentres(): void
    {
        $mapper = $this->mapper();

        foreach ([['rank', 'abc'], ['title', '1'], ['missing', '1']] as [$field, $center]) {
            try {
                $mapper->proximityScale('circleci-main', $field, $center);
                $this->fail(sprintf('Expected an exception for field "%s".', $field));
            } catch (ElasticSearchException $e) {
                $this->assertStringContainsString($field, $e->getMessage());
            }
        }
    }

}
