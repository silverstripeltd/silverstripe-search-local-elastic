<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Translators;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;
use SilverStripe\SearchLocalElastic\Operation;
use SilverStripe\SearchLocalElastic\Support\IndexNaming;

/**
 * Translates `POST /{engine}/spelling_suggestion` (did-you-mean) into an
 * Elasticsearch `_search` with a `phrase` suggester and maps the ES `suggest`
 * block back into the Bifröst spelling-suggestion response shape that
 * {@see \SilverStripe\DiscovererBifrost\Processors\SpellingSuggestionsProcessor}
 * reads.
 *
 * The Bifröst request supplies `query`, `fields` and `size` (max suggestions).
 * A `phrase` suggester needs a field analysed with word shingles, so we run it
 * against the `<field>.trigram` sub-field produced by
 * {@see \SilverStripe\SearchLocalElastic\Support\SchemaMapper}.
 */
class SpellingSuggestionTranslator implements EndpointTranslator
{

    /**
     * Bifröst allows 1–10 suggestions and defaults to 1 when `size` is omitted
     * (see {@see \Silverstripe\Search\Client\Model\SpellingSuggestionRequest}).
     */
    private const int DEFAULT_SIZE = 1;

    /**
     * The shingle-analysed sub-field a `phrase` suggester must target. Added to
     * every text field by the SchemaMapper as `<field>.trigram`.
     */
    private const string TRIGRAM_SUFFIX = '.trigram';

    /**
     * The named suggester in the ES request; the same name keys the response
     * `suggest` block, so it is reused on both sides.
     */
    private const string SUGGESTER_NAME = 'spelling';

    // Bifröst request keys.
    private const string KEY_QUERY = 'query';

    private const string KEY_FIELDS = 'fields';

    private const string KEY_SIZE = 'size';

    // Bifröst response keys (DocumentField shape read by the SDK normalizer).
    private const string RESULT_RAW = 'raw';

    private const string RESULT_KEY = 'results';

    // ES request/response keys.
    private const string ES_SUGGEST = 'suggest';

    private const string ES_TEXT = 'text';

    private const string ES_PHRASE = 'phrase';

    private const string ES_FIELD = 'field';

    private const string ES_SIZE = 'size';

    private const string ES_QUERY = 'query';

    private const string ES_OPTIONS = 'options';

    public function __construct(
        private readonly PsrResponseFactory $responseFactory,
        private readonly ElasticClient $client,
    ) {
    }

    public function supports(RequestRoute $route): bool
    {
        return $route->getOperation() === Operation::SpellingSuggestion;
    }

    public function translate(RequestRoute $route, RequestInterface $request): ResponseInterface
    {
        $engine = (string) $route->getEngine();
        $payload = $this->decodePayload($request);

        $query = trim((string) ($payload[self::KEY_QUERY] ?? ''));

        if ($query === '') {
            return $this->responseFactory->json([self::RESULT_KEY => []]);
        }

        $body = $this->buildQuery($payload, $query);
        $esResponse = $this->client->search(IndexNaming::toIndex($engine), $body);

        return $this->responseFactory->json($this->mapResponse($esResponse));
    }

    /**
     * @return array<string, mixed>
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

    /**
     * Build an ES `_search` body carrying a single `phrase` suggester over the
     * first requested field's `.trigram` sub-field.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function buildQuery(array $payload, string $query): array
    {
        $size = max(1, (int) ($payload[self::KEY_SIZE] ?? self::DEFAULT_SIZE));

        return [
            self::ES_SUGGEST => [
                self::ES_TEXT => $query,
                self::SUGGESTER_NAME => [
                    self::ES_PHRASE => [
                        self::ES_FIELD => $this->suggestField($payload),
                        self::ES_SIZE => $size,
                    ],
                ],
            ],
            // The suggester ignores hits; avoid transferring documents.
            self::ES_SIZE => 0,
        ];
    }

    /**
     * Resolve the `.trigram` sub-field to run the phrase suggester against, using
     * the first requested field. Falls back to a wildcard-safe default when the
     * request omits `fields`.
     *
     * @param array<string, mixed> $payload
     */
    private function suggestField(array $payload): string
    {
        $fields = $payload[self::KEY_FIELDS] ?? null;
        $field = self::ES_TEXT;

        if (is_array($fields) && $fields !== []) {
            $field = (string) reset($fields);
        }

        return $field . self::TRIGRAM_SUFFIX;
    }

    /**
     * Map the ES `suggest.<name>[0].options[].text` corrections into the Bifröst
     * `{results: [{raw: <text>}]}` shape the SDK deserialises into
     * {@see \Silverstripe\Search\Client\Model\SpellingSuggestionResponse}.
     *
     * @param array<string, mixed> $esResponse
     * @return array<string, list<array<string, mixed>>>
     */
    private function mapResponse(array $esResponse): array
    {
        $suggest = $esResponse[self::ES_SUGGEST][self::SUGGESTER_NAME] ?? null;

        if (!is_array($suggest)) {
            return [self::RESULT_KEY => []];
        }

        $results = [];

        foreach ($suggest as $entry) {
            foreach ((array) (($entry[self::ES_OPTIONS] ?? [])) as $option) {
                $text = is_array($option) ? ($option[self::ES_TEXT] ?? null) : null;

                if ($text !== null && $text !== '') {
                    $results[] = [self::RESULT_RAW => (string) $text];
                }
            }
        }

        return [self::RESULT_KEY => $results];
    }

}
