<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Exception;

use RuntimeException;

/**
 * Thrown when a call to the local Elasticsearch server fails or returns an
 * unexpected response.
 */
class ElasticSearchException extends RuntimeException
{

}
