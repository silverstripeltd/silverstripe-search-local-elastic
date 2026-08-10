<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Translators;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SilverStripe\SearchLocalElastic\Client\ElasticClient;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;
use SilverStripe\SearchLocalElastic\Operation;
use SilverStripe\SearchLocalElastic\Support\IndexNaming;
use SilverStripe\SearchLocalElastic\Support\SchemaMapper;
use SilverStripe\Forager\Service\IndexConfiguration;

/**
 * Translates `POST /engines` (collection-level, no engine in the path) into the
 * idempotent creation of every configured index in Elasticsearch. For each
 * configured suffix we `PUT /{index}` with the {@see SchemaMapper} definition when
 * the index is absent.
 *
 * Emits the {@see \Silverstripe\Search\Client\Model\EnginesResponse} shape
 * `{"results": [{"name": "<engine>"}, ...]}` (see EnginesResponseNormalizer +
 * EngineNormalizer), one entry per configured engine.
 */
class EnginesTranslator implements EndpointTranslator
{

    public function __construct(
        private readonly PsrResponseFactory $responseFactory,
        private readonly ElasticClient $client,
        private readonly SchemaMapper $schemaMapper,
        private readonly IndexConfiguration $configuration,
    ) {
    }

    public function supports(RequestRoute $route): bool
    {
        return $route->getOperation() === Operation::EnginesCreate;
    }

    public function translate(RequestRoute $route, RequestInterface $request): ResponseInterface
    {
        $results = [];

        foreach (array_keys($this->configuration->getIndexConfigurations()) as $suffix) {
            $engine = $this->configuration->environmentizeIndex((string) $suffix);
            $this->ensureIndex((string) $suffix, IndexNaming::toIndex($engine));
            $results[] = ['name' => $engine];
        }

        return $this->responseFactory->json(['results' => $results]);
    }

    private function ensureIndex(string $suffix, string $index): void
    {
        if ($this->client->indexExists($index)) {
            return;
        }

        $this->client->send('PUT', $index, $this->schemaMapper->indexDefinition($suffix));
    }

}
