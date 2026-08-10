<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Translators;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;

/**
 * Translates a single Bifröst API operation into one or more Elasticsearch calls
 * and returns a PSR-7 response shaped as the Bifröst SDK expects to deserialise.
 *
 * Implementations are registered with {@see ElasticTranslatingHttpClient}, which
 * dispatches each intercepted request to the first translator that supports it.
 */
interface EndpointTranslator
{

    public function supports(RequestRoute $route): bool;

    public function translate(RequestRoute $route, RequestInterface $request): ResponseInterface;

}
