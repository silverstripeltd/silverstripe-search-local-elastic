<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Client;

use GuzzleHttp\Client as GuzzleClient;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Factory;

/**
 * Builds an {@see ElasticClient} pointed at the local Elasticsearch server.
 *
 * The base URL is read from `BIFROST_ENDPOINT` (repurposed to point at
 * `http://localhost:9200` when the translation layer is enabled), so no new
 * connection env var is introduced.
 */
class ElasticClientFactory implements Factory
{

    public function create(string $service, array $params = []): ?object
    {
        $base = rtrim((string) Environment::getEnv('BIFROST_ENDPOINT'), '/') . '/';

        $guzzle = new GuzzleClient([
            'base_uri' => $base,
            'http_errors' => false,
            'timeout' => 10,
        ]);

        return new ElasticClient($guzzle);
    }

}
