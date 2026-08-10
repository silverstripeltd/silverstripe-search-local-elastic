<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Translators;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\Exception\ElasticSearchException;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;
use SilverStripe\SearchLocalElastic\Operation;
use SilverStripe\SearchLocalElastic\Support\IndexNaming;

/**
 * Translates every Bifröst synonym operation into the equivalent Elasticsearch
 * `_synonyms` API call (GA in ES ≥ 8.10) and maps the result back into the
 * response shape the Bifröst SDK endpoint deserialises.
 *
 * The engine name (index name) is used as the ES synonym *set* id, matching how
 * Bifröst uses the engine name as the "synonym collection id".
 *
 * | Bifröst op (method path)             | ES call(s)                                | SDK Model emitted    |
 * |--------------------------------------|-------------------------------------------|----------------------|
 * | GET    /{engine}/synonyms            | `GET /_synonyms/{set}`                    | `SynonymRule[]`      |
 * | POST   /{engine}/synonyms            | `PUT /_synonyms/{set}/{generated-id}`     | `SynonymRule`        |
 * | GET    /{engine}/synonyms/{ruleId}   | `GET /_synonyms/{set}/{ruleId}`           | `SynonymRule`        |
 * | PUT    /{engine}/synonyms/{ruleId}   | `PUT /_synonyms/{set}/{ruleId}`           | `SynonymRule`        |
 * | DELETE /{engine}/synonyms/{ruleId}   | `DELETE /_synonyms/{set}/{ruleId}`        | `ResponseSuccess`    |
 *
 * Payload shapes were confirmed from each endpoint's `transformResponseBody` and
 * the matching Model/Normalizer in `silverstripe/silverstripe-search-client-php`:
 *  - `SynonymRuleRequest` (request body): `{synonyms: string}`.
 *  - `SynonymRule` (list/get/create/update response): `{id: string, synonyms: string}`.
 *  - `ResponseSuccess` (delete response): `{success: bool}`.
 * The ES `_synonyms` rule shape is `{id, synonyms: "a, b, c"}` — a direct 1:1 map.
 */
class SynonymsTranslator implements EndpointTranslator
{

    /** ES `_synonyms` API root (a top-level ES endpoint, not under an index). */
    private const string SYNONYMS_ROOT = '_synonyms';

    /** SDK/ES rule field keys (identical between the two schemas). */
    private const string ID_FIELD = 'id';

    private const string SYNONYMS_FIELD = 'synonyms';

    /** Key holding the rule list in the ES `GET /_synonyms/{set}` response. */
    private const string ES_SET_RULES_KEY = 'synonyms_set';

    /** `ResponseSuccess` body key ({@see \Silverstripe\Search\Client\Model\ResponseSuccess}). */
    private const string SUCCESS_FIELD = 'success';

    /** Prefix for the rule id we mint on POST (ES has no auto-id create). */
    private const string GENERATED_ID_PREFIX = 'rule-';

    /**
     * @var Operation[]
     */
    private const array SUPPORTED = [
        Operation::SynonymsList,
        Operation::SynonymsCreate,
        Operation::SynonymGet,
        Operation::SynonymUpdate,
        Operation::SynonymDelete,
    ];

    public function __construct(
        private readonly PsrResponseFactory $responseFactory,
        private readonly ElasticClient $client,
    ) {
    }

    public function supports(RequestRoute $route): bool
    {
        return in_array($route->getOperation(), self::SUPPORTED, true);
    }

    public function translate(RequestRoute $route, RequestInterface $request): ResponseInterface
    {
        $setId = IndexNaming::toIndex((string) $route->getEngine());
        $payload = $this->decodePayload($request);

        return match ($route->getOperation()) {
            Operation::SynonymsList => $this->list($setId),
            Operation::SynonymsCreate => $this->create($setId, $payload),
            Operation::SynonymGet => $this->get($setId, (string) $route->getSynonymId()),
            Operation::SynonymUpdate => $this->update($setId, (string) $route->getSynonymId(), $payload),
            Operation::SynonymDelete => $this->delete($setId, (string) $route->getSynonymId()),
            default => $this->responseFactory->json([]),
        };
    }

    /**
     * List every rule in the set via `GET /_synonyms/{set}` and map to the
     * `SynonymRule[]` array the SDK deserialises (`[{id, synonyms}, ...]`).
     */
    private function list(string $setId): ResponseInterface
    {
        $esResponse = $this->client->send('GET', $this->setPath($setId));
        $rules = $esResponse[self::ES_SET_RULES_KEY] ?? [];

        $results = array_map(
            fn (array $rule): array => $this->rule($rule),
            array_values(is_array($rules) ? $rules : []),
        );

        return $this->responseFactory->json($results);
    }

    /**
     * Create a rule. ES has no "auto-generate id" endpoint, so we mint an id and
     * `PUT /_synonyms/{set}/{id}`, then echo back the `SynonymRule` `{id, synonyms}`.
     *
     * @param array<string, mixed> $payload
     */
    private function create(string $setId, array $payload): ResponseInterface
    {
        $ruleId = $this->generateRuleId();
        $synonyms = (string) ($payload[self::SYNONYMS_FIELD] ?? '');

        $this->putRule($setId, $ruleId, $synonyms);

        return $this->responseFactory->json($this->rule([
            self::ID_FIELD => $ruleId,
            self::SYNONYMS_FIELD => $synonyms,
        ]));
    }

    /**
     * Fetch a single rule via `GET /_synonyms/{set}/{ruleId}` and map to `SynonymRule`.
     */
    private function get(string $setId, string $ruleId): ResponseInterface
    {
        $esResponse = $this->client->send('GET', $this->rulePath($setId, $ruleId));

        return $this->responseFactory->json($this->rule([
            self::ID_FIELD => (string) ($esResponse[self::ID_FIELD] ?? $ruleId),
            self::SYNONYMS_FIELD => (string) ($esResponse[self::SYNONYMS_FIELD] ?? ''),
        ]));
    }

    /**
     * Create or update a rule at a known id via `PUT /_synonyms/{set}/{ruleId}`.
     *
     * @param array<string, mixed> $payload
     */
    private function update(string $setId, string $ruleId, array $payload): ResponseInterface
    {
        $synonyms = (string) ($payload[self::SYNONYMS_FIELD] ?? '');

        $this->putRule($setId, $ruleId, $synonyms);

        return $this->responseFactory->json($this->rule([
            self::ID_FIELD => $ruleId,
            self::SYNONYMS_FIELD => $synonyms,
        ]));
    }

    /**
     * Delete a rule via `DELETE /_synonyms/{set}/{ruleId}` and report `{success:true}`
     * ({@see \Silverstripe\Search\Client\Model\ResponseSuccess}).
     */
    private function delete(string $setId, string $ruleId): ResponseInterface
    {
        $this->client->send('DELETE', $this->rulePath($setId, $ruleId));

        return $this->responseFactory->json([self::SUCCESS_FIELD => true]);
    }

    /**
     * Write a single rule into the set.
     *
     * ES rejects a per-rule `PUT /_synonyms/{set}/{rule}` until the set itself
     * exists, so when that fails we bootstrap the set with this single rule via
     * `PUT /_synonyms/{set}`. The fallback only triggers when the per-rule write
     * failed (i.e. the set was absent), so no existing rules are lost.
     */
    private function putRule(string $setId, string $ruleId, string $synonyms): void
    {
        try {
            $this->client->send('PUT', $this->rulePath($setId, $ruleId), [
                self::SYNONYMS_FIELD => $synonyms,
            ]);
        } catch (ElasticSearchException $e) {
            $this->client->send('PUT', $this->setPath($setId), [
                self::ES_SET_RULES_KEY => [
                    [self::ID_FIELD => $ruleId, self::SYNONYMS_FIELD => $synonyms],
                ],
            ]);
        }
    }

    /**
     * Normalise an ES/Bifröst rule to the `SynonymRule` `{id, synonyms}` shape.
     *
     * @param array<string, mixed> $rule
     * @return array{id: string, synonyms: string}
     */
    private function rule(array $rule): array
    {
        return [
            self::ID_FIELD => (string) ($rule[self::ID_FIELD] ?? ''),
            self::SYNONYMS_FIELD => (string) ($rule[self::SYNONYMS_FIELD] ?? ''),
        ];
    }

    private function setPath(string $setId): string
    {
        return self::SYNONYMS_ROOT . '/' . $setId;
    }

    private function rulePath(string $setId, string $ruleId): string
    {
        return $this->setPath($setId) . '/' . $ruleId;
    }

    private function generateRuleId(): string
    {
        return self::GENERATED_ID_PREFIX . bin2hex(random_bytes(8));
    }

    /**
     * @return array<string, mixed>|list<mixed>
     */
    private function decodePayload(RequestInterface $request): array
    {
        $stream = $request->getBody();

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $raw = (string) $stream;

        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

}
