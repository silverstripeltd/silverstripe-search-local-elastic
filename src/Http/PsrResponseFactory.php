<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Builds the PSR-7 responses the translation layer hands back to the Bifröst SDK.
 * The SDK's endpoints only accept a JSON body on a matching status code, so this
 * always sets a JSON content type.
 */
class PsrResponseFactory
{

    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
    ) {
    }

    /**
     * @param array<string, mixed>|list<mixed> $data
     */
    public function json(array $data, int $status = 200): ResponseInterface
    {
        $body = json_encode($data, JSON_THROW_ON_ERROR);

        return $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streamFactory->createStream($body));
    }

}
