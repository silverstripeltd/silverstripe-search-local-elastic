<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Support;

use SilverStripe\Core\Config\Configurable;
use SilverStripe\Forager\Service\IndexConfiguration;
use SilverStripe\SearchLocalElastic\Exception\ElasticSearchException;

/**
 * Turns a Bifröst index suffix's configured fields into an Elasticsearch index
 * definition (settings + mappings). This is the single source of truth for the ES
 * mapping shape the translation layer creates indices with, so search, suggestion
 * and filter behaviour all agree on the sub-fields available per field.
 *
 * The forager field type (`options.type`, default `text`) drives the ES type:
 *  - `date`        -> {type: date}
 *  - `number`      -> {type: double}
 *  - `geolocation` -> {type: geo_point}
 *  - identity/keyword fields (see $keyword_fields) -> {type: keyword}
 *  - everything else (text) -> a `text` field with `keyword`, `suggest`
 *    (search_as_you_type) and `trigram` (shingle-analysed) sub-fields.
 */
class SchemaMapper
{

    use Configurable;

    public const string TYPE_DATE = 'date';

    public const string TYPE_NUMBER = 'number';

    public const string TYPE_GEOLOCATION = 'geolocation';

    public const string TYPE_TEXT = 'text';

    private const string FIELD_TYPE_OPTION = 'type';

    private const string ANALYZER_TRIGRAM = 'trigram';

    private const string ANALYZER_DEFAULT = 'default';

    private const string FILTER_ASCII_FOLDING = 'asciifolding';

    private const string KEYWORD_SUB_FIELD = '.keyword';

    private const string DEFAULT_DATE_SCALE = '30d';

    private const string DEFAULT_GEOLOCATION_SCALE = '10km';

    /**
     * Search field names the consuming project wants mapped as ES `keyword`
     * (instead of the default analysed `text` + sub-fields), for identity fields that
     * are never searched as full text. Empty by default — the module makes no
     * assumptions about the project's fields; configure per project, e.g.:
     *
     * ```yaml
     * SilverStripe\SearchLocalElastic\Support\SchemaMapper:
     *   keyword_fields:
     *     - my_identity_field
     * ```
     *
     * @var string[]
     */
    private static array $keyword_fields = [];

    /**
     * The longest text value, in characters, that is copied into a text field's `keyword`
     * sub-field. Longer values stay searchable as full text, but drop out of value facets,
     * exact-match filters and sorts. Raise it when a faceted or filtered field holds long
     * values; above 8100, a value of multi-byte characters can pass Lucene's 32,766-byte
     * term limit and fail to index:
     *
     * ```yaml
     * ---
     * Only:
     *   classexists: 'SilverStripe\SearchLocalElastic\Support\SchemaMapper'
     * ---
     * SilverStripe\SearchLocalElastic\Support\SchemaMapper:
     *   keyword_ignore_above: 8100
     * ```
     */
    private static int $keyword_ignore_above = 256;

    /**
     * Proximity boost scales per field name, overriding every other scale for that field.
     * Values are passed to Elasticsearch exactly as given (a number, or a distance or
     * duration string such as `10km` or `30d`). Set this when distant documents tie. Empty by default; configure per project, e.g.:
     *
     * ```yaml
     * ---
     * Only:
     *   classexists: 'SilverStripe\SearchLocalElastic\Support\SchemaMapper'
     * ---
     * SilverStripe\SearchLocalElastic\Support\SchemaMapper:
     *   proximity_scales:
     *     popularity: 10000
     *     location: 2.5km
     * ```
     *
     * @var array<string, int|float|string>
     */
    private static array $proximity_scales = [];

    /**
     * Proximity boost scales per field type (`number`, `date`, `geolocation`), used when a
     * field has no entry in `proximity_scales`. A type left out falls back to the built-in
     * scale. Empty by default; configure per project, e.g.:
     *
     * ```yaml
     * ---
     * Only:
     *   classexists: 'SilverStripe\SearchLocalElastic\Support\SchemaMapper'
     * ---
     * SilverStripe\SearchLocalElastic\Support\SchemaMapper:
     *   proximity_scale_defaults:
     *     number: 500
     *     date: 14d
     * ```
     *
     * @var array<string, int|float|string>
     */
    private static array $proximity_scale_defaults = [];

    public function __construct(private readonly IndexConfiguration $configuration)
    {
    }

    /**
     * Build the full ES index definition for a configured suffix.
     *
     * @return array{settings: array<string, mixed>, mappings: array{properties: array<string, mixed>}}
     */
    public function indexDefinition(string $indexSuffix): array
    {
        return [
            'settings' => $this->settings(),
            'mappings' => ['properties' => $this->properties($indexSuffix)],
        ];
    }

    /**
     * Given a full engine name from a request path (e.g. `circleci-main`), find the
     * configured suffix whose environmentised name matches it (case-insensitive).
     */
    public function resolveSuffix(string $engine): ?string
    {
        $needle = strtolower(trim($engine));

        foreach (array_keys($this->configuration->getIndexConfigurations()) as $suffix) {
            $environmentised = strtolower($this->configuration->environmentizeIndex((string) $suffix));

            if ($environmentised === $needle) {
                return (string) $suffix;
            }
        }

        return null;
    }

    /**
     * The ES field to sort or exact-match filter a configured field on for the given
     * engine: a text field's `keyword` sub-field, since analysed text can be neither
     * sorted nor matched whole by a `term` query, or the field itself. A field or
     * engine this configuration does not know is returned unchanged.
     */
    public function exactMatchField(string $engine, string $field): string
    {
        if (in_array($field, $this->config()->get('keyword_fields'), true)) {
            return $field;
        }

        $type = $this->configuredFieldType($engine, $field);

        return $type === self::TYPE_TEXT ? $field . self::KEYWORD_SUB_FIELD : $field;
    }

    /**
     * The ES field a value facet on a field aggregates over for the given engine: the field itself when it
     * is a keyword field or a configured non-text field, otherwise its `keyword` sub-field. A field or engine
     * this configuration does not know gets the sub-field too, as Elasticsearch maps unknown strings as text.
     */
    public function aggregatableField(string $engine, string $field): string
    {
        if (in_array($field, $this->config()->get('keyword_fields'), true)) {
            return $field;
        }

        $type = $this->configuredFieldType($engine, $field);

        return $type === null || $type === self::TYPE_TEXT ? $field . self::KEYWORD_SUB_FIELD : $field;
    }

    /**
     * The ES field a value boost on a configured field matches its values against.
     *
     * @param string $engine - the Bifröst engine name the search targets
     * @param string $field - the field the boost applies to
     * @return string - the field's exact-match form, as {@see exactMatchField()} gives it
     * @throws ElasticSearchException - when the field is a geolocation field, which has no exact-match form
     */
    public function valueBoostField(string $engine, string $field): string
    {
        if ($this->configuredFieldType($engine, $field) === self::TYPE_GEOLOCATION) {
            throw new ElasticSearchException(
                sprintf('Value boost on field "%s" is not valid for a geolocation field.', $field),
            );
        }

        return $this->exactMatchField($engine, $field);
    }

    /**
     * The scale of a proximity boost's decay function for a field and centre: the field's
     * `proximity_scales` entry, else its type's `proximity_scale_defaults` entry, else the
     * built-in scale. Configured scales are returned exactly as given.
     *
     * @param string $engine - the Bifröst engine name the search targets
     * @param string $field - the configured field the boost applies to
     * @param string $center - the boost's centre (origin) value
     * @return int|float|string - the scale to send to Elasticsearch
     * @throws ElasticSearchException - when the field is unknown, not a number, date or geolocation field,
     *     listed in `keyword_fields`, or a number field whose centre is not numeric
     */
    public function proximityScale(string $engine, string $field, string $center): int|float|string
    {
        $type = $this->configuredFieldType($engine, $field);

        if ($type === null) {
            throw new ElasticSearchException(
                sprintf('Proximity boost on field "%s" needs a field defined in the index configuration.', $field),
            );
        }

        if (!in_array($type, [self::TYPE_NUMBER, self::TYPE_DATE, self::TYPE_GEOLOCATION], true)) {
            throw new ElasticSearchException(
                sprintf('Proximity boost on field "%s" is not valid for a %s field.', $field, $type),
            );
        }

        // A field in `keyword_fields` is mapped as `keyword` whatever its configured type, and ES decays only
        // numeric, date and geo fields.
        if (in_array($field, $this->config()->get('keyword_fields'), true)) {
            throw new ElasticSearchException(
                sprintf('Proximity boost on field "%s" is not valid for a keyword field.', $field),
            );
        }

        if ($type === self::TYPE_NUMBER && !is_numeric($center)) {
            throw new ElasticSearchException(
                sprintf('Proximity boost on number field "%s" has a non-numeric center "%s".', $field, $center),
            );
        }

        $scales = $this->config()->get('proximity_scales') ?? [];
        $defaults = $this->config()->get('proximity_scale_defaults') ?? [];

        return $scales[$field] ?? $defaults[$type] ?? match ($type) {
            self::TYPE_NUMBER => max(1, (int) floor(abs((float) $center) / 2)),
            self::TYPE_DATE => self::DEFAULT_DATE_SCALE,
            default => self::DEFAULT_GEOLOCATION_SCALE,
        };
    }

    /**
     * The forager field type the index configuration gives a field for the engine.
     *
     * @param string $engine - the Bifröst engine name the search targets
     * @param string $field - the field to look up
     * @return string|null - the field type (`text` when unset), or `null` when the engine or field is not configured
     */
    private function configuredFieldType(string $engine, string $field): ?string
    {
        $suffix = $this->resolveSuffix($engine);
        $indexData = $suffix === null ? null : $this->configuration->getIndexDataForSuffix($suffix);

        if ($indexData === null) {
            return null;
        }

        foreach ($indexData->getFields() as $configuredField) {
            if ($configuredField->getSearchFieldName() === $field) {
                return (string) ($configuredField->getOption(self::FIELD_TYPE_OPTION) ?? self::TYPE_TEXT);
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function properties(string $indexSuffix): array
    {
        $indexData = $this->configuration->getIndexDataForSuffix($indexSuffix);

        if ($indexData === null) {
            return [];
        }

        $properties = [];

        foreach ($indexData->getFields() as $field) {
            $type = (string) ($field->getOption(self::FIELD_TYPE_OPTION) ?? self::TYPE_TEXT);
            $properties[$field->getSearchFieldName()] = $this->mapField($field->getSearchFieldName(), $type);
        }

        return $properties;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapField(string $name, string $type): array
    {
        if (in_array($name, $this->config()->get('keyword_fields'), true)) {
            return ['type' => 'keyword'];
        }

        return match ($type) {
            self::TYPE_DATE => ['type' => 'date'],
            self::TYPE_NUMBER => ['type' => 'double'],
            self::TYPE_GEOLOCATION => ['type' => 'geo_point'],
            default => $this->textField(),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function textField(): array
    {
        return [
            'type' => 'text',
            'fields' => [
                'keyword' => ['type' => 'keyword', 'ignore_above' => $this->config()->get('keyword_ignore_above')],
                'suggest' => ['type' => 'search_as_you_type'],
                'trigram' => ['type' => 'text', 'analyzer' => self::ANALYZER_TRIGRAM],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        return [
            'analysis' => [
                'filter' => [
                    self::ANALYZER_TRIGRAM => [
                        'type' => 'shingle',
                        'min_shingle_size' => 2,
                        'max_shingle_size' => 3,
                    ],
                ],
                'analyzer' => [
                    // The index default, so every text field and its `suggest` sub-fields match
                    // regardless of accents ("maori" finds "Māori"), as Bifröst does.
                    self::ANALYZER_DEFAULT => [
                        'type' => 'custom',
                        'tokenizer' => 'standard',
                        'filter' => ['lowercase', self::FILTER_ASCII_FOLDING],
                    ],
                    self::ANALYZER_TRIGRAM => [
                        'type' => 'custom',
                        'tokenizer' => 'standard',
                        'filter' => ['lowercase', self::FILTER_ASCII_FOLDING, self::ANALYZER_TRIGRAM],
                    ],
                ],
            ],
        ];
    }

}
