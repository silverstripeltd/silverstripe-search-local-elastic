<?php declare(strict_types=1);

namespace SilverStripe\SearchLocalElastic\Http;

use Psr\Http\Message\RequestInterface;
use SilverStripe\SearchLocalElastic\Operation;

/**
 * Immutable value object describing an incoming Bifröst SDK request in terms the
 * translation layer cares about: the HTTP method, the target engine, the resolved
 * {@see Operation}, and (for synonym rules) the trailing rule id.
 *
 * The Bifröst SDK builds paths like `/{engine}/search` and `/engines`; when routed
 * through the module's client the `/api/v1` prefix is also present. Both forms are
 * accepted here so the layer works with or without the prefix plugin applied.
 */
final class RequestRoute
{

    private function __construct(
        private readonly string $method,
        private readonly ?string $engine,
        private readonly Operation $operation,
        private readonly ?string $synonymId,
    ) {
    }

    public static function fromRequest(RequestInterface $request): self
    {
        $method = strtoupper($request->getMethod());
        $segments = self::segments($request->getUri()->getPath());

        return self::resolve($method, $segments);
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getEngine(): ?string
    {
        return $this->engine;
    }

    public function getOperation(): Operation
    {
        return $this->operation;
    }

    public function getSynonymId(): ?string
    {
        return $this->synonymId;
    }

    /**
     * @return string[]
     */
    private static function segments(string $path): array
    {
        // Drop the optional `/api/v1` prefix added by the SDK's AddPathPlugin.
        $path = preg_replace('#^/api/v1#', '', $path) ?? $path;

        return array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''));
    }

    /**
     * @param string[] $segments
     */
    private static function resolve(string $method, array $segments): self
    {
        // Collection-level: POST /engines
        if (($segments[0] ?? null) === 'engines') {
            $operation = $method === 'POST' ? Operation::EnginesCreate : Operation::Unknown;

            return new self($method, null, $operation, null);
        }

        $engine = $segments[0] ?? null;
        $resource = $segments[1] ?? '';
        $sub = $segments[2] ?? null;

        if ($engine === null) {
            return new self($method, null, Operation::Unknown, null);
        }

        [$operation, $synonymId] = self::resolveOperation($method, $resource, $sub);

        return new self($method, $engine, $operation, $synonymId);
    }

    /**
     * @return array{0: Operation, 1: string|null}
     */
    private static function resolveOperation(string $method, string $resource, ?string $sub): array
    {
        return match ($resource) {
            'search' => [Operation::Search, null],
            'query_suggestion' => [Operation::QuerySuggestion, null],
            'spelling_suggestion' => [Operation::SpellingSuggestion, null],
            'schema' => [$method === 'GET' ? Operation::SchemaGet : Operation::SchemaUpdate, null],
            'settings' => [$method === 'GET' ? Operation::SettingsGet : Operation::SettingsUpdate, null],
            'documents' => [self::documentsOperation($method, $sub), null],
            'synonyms' => self::synonymsOperation($method, $sub),
            default => [Operation::Unknown, null],
        };
    }

    private static function documentsOperation(string $method, ?string $sub): Operation
    {
        if ($sub === 'list') {
            return Operation::DocumentsList;
        }

        return match ($method) {
            'POST' => Operation::DocumentsAdd,
            'PATCH' => Operation::DocumentsPatch,
            'DELETE' => Operation::DocumentsDelete,
            'GET' => Operation::DocumentsGet,
            default => Operation::Unknown,
        };
    }

    /**
     * @return array{0: Operation, 1: string|null}
     */
    private static function synonymsOperation(string $method, ?string $sub): array
    {
        if ($sub === null) {
            return [$method === 'POST' ? Operation::SynonymsCreate : Operation::SynonymsList, null];
        }

        $operation = match ($method) {
            'GET' => Operation::SynonymGet,
            'PUT' => Operation::SynonymUpdate,
            'DELETE' => Operation::SynonymDelete,
            default => Operation::Unknown,
        };

        return [$operation, $sub];
    }

}
