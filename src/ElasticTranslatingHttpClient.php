<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SilverStripe\SearchLocalElastic\Http\PsrResponseFactory;
use SilverStripe\SearchLocalElastic\Http\RequestRoute;
use SilverStripe\SearchLocalElastic\Translators\EndpointTranslator;

/**
 * The single seam of the local-Elasticsearch layer.
 *
 * It is a PSR-18 HTTP client that is injected into the Bifröst SDK clients in
 * place of the default Guzzle client (see app/_config/search-elastic.yml). Every
 * Bifröst request the module makes therefore arrives here fully-formed; we resolve
 * it to an {@see Operation} and hand it to the first {@see EndpointTranslator} that
 * claims it. Nothing else in the Bifrost modules changes.
 */
class ElasticTranslatingHttpClient implements ClientInterface
{

    /**
     * @param EndpointTranslator[] $translators
     */
    public function __construct(
        private readonly PsrResponseFactory $responseFactory,
        private readonly array $translators = [],
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $route = RequestRoute::fromRequest($request);

        foreach ($this->translators as $translator) {
            if ($translator->supports($route)) {
                return $translator->translate($route, $request);
            }
        }

        // No translator claimed this operation. Return a harmless empty body so the
        // SDK does not fatal; operations exercised by the app always have a
        // translator registered.
        return $this->responseFactory->json([], 200);
    }

}
