<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Support;

use SilverStripe\Core\Config\Configurable;
use SilverStripe\Forager\Service\IndexConfiguration;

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

    private const int KEYWORD_IGNORE_ABOVE = 256;

    private const string KEYWORD_SUB_FIELD = '.keyword';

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

        $suffix = $this->resolveSuffix($engine);
        $indexData = $suffix === null ? null : $this->configuration->getIndexDataForSuffix($suffix);

        if ($indexData === null) {
            return $field;
        }

        foreach ($indexData->getFields() as $configuredField) {
            if ($configuredField->getSearchFieldName() !== $field) {
                continue;
            }

            $type = (string) ($configuredField->getOption(self::FIELD_TYPE_OPTION) ?? self::TYPE_TEXT);

            return $type === self::TYPE_TEXT ? $field . self::KEYWORD_SUB_FIELD : $field;
        }

        return $field;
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
                'keyword' => ['type' => 'keyword', 'ignore_above' => self::KEYWORD_IGNORE_ABOVE],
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
                    self::ANALYZER_TRIGRAM => [
                        'type' => 'custom',
                        'tokenizer' => 'standard',
                        'filter' => ['lowercase', self::ANALYZER_TRIGRAM],
                    ],
                ],
            ],
        ];
    }

}
