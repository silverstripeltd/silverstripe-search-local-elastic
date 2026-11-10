<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Translators\Search;

use SilverStripe\SearchLocalElastic\Exception\ElasticSearchException;
use SilverStripe\SearchLocalElastic\Support\SchemaMapper;

/**
 * Translates a Bifröst search request's `boosts` payload into Elasticsearch `function_score` functions.
 *
 * Value boosts become `terms` filter functions and proximity boosts decay functions, each weighted by the
 * boost factor. Malformed boosts throw {@see ElasticSearchException}, as hosted Bifröst would reject
 * them.
 */
class BoostFunctionBuilder
{

    private const string TYPE_VALUE = 'value';

    private const string TYPE_PROXIMITY = 'proximity';

    private const int MAX_FACTOR = 10;

    /**
     * A function that matches every document and adds nothing to its score.
     */
    private const array ZERO_SCORE_FUNCTION = ['script_score' => ['script' => ['source' => '0']]];

    /**
     * Bifröst proximity `function` values mapped to the Elasticsearch decay function key.
     */
    private const array DECAY_FUNCTIONS = [
        'gaussian' => 'gauss',
        'exponential' => 'exp',
        'linear' => 'linear',
    ];

    /**
     * @param SchemaMapper $schemaMapper - resolves the ES field a boost applies to
     */
    public function __construct(private readonly SchemaMapper $schemaMapper)
    {
    }

    /**
     * Build the `function_score` functions for a request's boosts, in request order, followed by a
     * zero-score function that matches every document.
     *
     * @param string $engine - the Bifröst engine name the search targets
     * @param array<string, mixed> $boosts - the decoded `boosts` payload, keyed by field name
     * @return list<array<string, mixed>> - the functions, empty when there are no boosts
     * @throws ElasticSearchException - when a boost is malformed or of an unsupported type
     */
    public function build(string $engine, array $boosts): array
    {
        $functions = [];

        foreach ($boosts as $field => $fieldBoosts) {
            if (!is_array($fieldBoosts)) {
                throw new ElasticSearchException(sprintf('Boosts on field "%s" must be a list.', $field));
            }

            foreach ($fieldBoosts as $boost) {
                if (!is_array($boost)) {
                    throw new ElasticSearchException(sprintf('Boost on field "%s" must be an object.', $field));
                }

                $functions[] = $this->buildFunction($engine, (string) $field, $boost);
            }
        }

        if (!$functions) {
            return [];
        }

        // ES scores a document that matches no function as 1, not 0, which would cut every value
        // boost's lead to its factor minus 1. Matching every document keeps the lead at the factor.
        $functions[] = self::ZERO_SCORE_FUNCTION;

        return $functions;
    }

    /**
     * Dispatch one boost entry to the builder for its type.
     *
     * @param string $engine - the Bifröst engine name the search targets
     * @param string $field - the field the boost applies to
     * @param array<string, mixed> $boost - one decoded boost entry
     * @return array<string, mixed> - a single `function_score` function
     */
    private function buildFunction(string $engine, string $field, array $boost): array
    {
        $type = $boost['type'] ?? null;
        $factor = $this->validFactor($field, $boost['factor'] ?? 1.0);

        return match ($type) {
            self::TYPE_VALUE => $this->buildValueFunction($engine, $field, $boost, $factor),
            self::TYPE_PROXIMITY => $this->buildProximityFunction($engine, $field, $boost, $factor),
            default => throw new ElasticSearchException(
                sprintf('Boost on field "%s" has an unknown type; expected "value" or "proximity".', $field),
            ),
        };
    }

    /**
     * Check a boost factor is a number within the allowed range.
     *
     * @param string $field - the field the boost applies to
     * @param mixed $factor - the raw `factor` from the payload
     * @return float - the factor, confirmed to be between 0 and 10
     */
    private function validFactor(string $field, mixed $factor): float
    {
        if (!is_int($factor) && !is_float($factor)) {
            throw new ElasticSearchException(sprintf('Boost on field "%s" has a non-numeric factor.', $field));
        }

        if ($factor < 0 || $factor > self::MAX_FACTOR) {
            throw new ElasticSearchException(
                sprintf('Boost on field "%s" has a factor of %s; it must be between 0 and 10.', $field, $factor),
            );
        }

        return (float) $factor;
    }

    /**
     * Build the `terms` filter function for a value boost.
     *
     * @param string $engine - the Bifröst engine name the search targets
     * @param string $field - the field the boost applies to
     * @param array<string, mixed> $boost - one decoded value boost entry
     * @param float $factor - the validated boost factor
     * @return array<string, mixed> - a `terms` filter function weighted by the factor
     */
    private function buildValueFunction(string $engine, string $field, array $boost, float $factor): array
    {
        $values = $boost['value'] ?? null;

        if (!is_array($values) || $values === []) {
            throw new ElasticSearchException(sprintf('Value boost on field "%s" needs at least one value.', $field));
        }

        return [
            'filter' => ['terms' => [$this->schemaMapper->exactMatchField($engine, $field) => array_values($values)]],
            'weight' => $factor,
        ];
    }

    /**
     * Build the decay function for a proximity boost.
     *
     * @param string $engine - the Bifröst engine name the search targets
     * @param string $field - the field the boost applies to
     * @param array<string, mixed> $boost - one decoded proximity boost entry
     * @param float $factor - the validated boost factor
     * @return array<string, mixed> - a decay function weighted by the factor, applied only to documents
     *     that have a value in the field
     */
    private function buildProximityFunction(string $engine, string $field, array $boost, float $factor): array
    {
        $center = $boost['center'] ?? null;

        if ((!is_string($center) && !is_int($center) && !is_float($center)) || $center === '') {
            throw new ElasticSearchException(sprintf('Proximity boost on field "%s" needs a center.', $field));
        }

        $function = $boost['function'] ?? null;

        if (!is_string($function) || !isset(self::DECAY_FUNCTIONS[$function])) {
            throw new ElasticSearchException(sprintf(
                'Proximity boost on field "%s" has an unknown function; '
                . 'expected "gaussian", "exponential" or "linear".',
                $field,
            ));
        }

        $center = (string) $center;

        return [
            // ES decay functions score a document with no value in the field as if it sat on the centre.
            'filter' => ['exists' => ['field' => $field]],
            self::DECAY_FUNCTIONS[$function] => [
                $field => [
                    'origin' => $center,
                    'scale' => $this->schemaMapper->proximityScale($engine, $field, $center),
                ],
            ],
            'weight' => $factor,
        ];
    }

}
