<?php

namespace Modules\Unifi\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Modules\Unifi\Models\UnifiConsole;

/**
 * Zugriff auf die UniFi Network Application einer Konsole.
 *
 * - lokal:  https://<konsole>/proxy/network/…  (API-Key aus Network → Integrations)
 * - Cloud:  https://api.ui.com/v1/connector/consoles/{console_id}/proxy/network/…  (Site-Manager-API-Key)
 *
 * „integration“ = offizielle API (/integration/v1/…), „legacy“ = inoffizielle Controller-API (/api/s/{site}/…),
 * die mehr Details liefert, sich aber mit Updates ändern kann.
 */
class UnifiClient
{
    public function __construct(
        protected string $networkBase,
        protected string $apiKey,
        protected bool $verifyTls = true,
        protected int $timeout = 20,
    ) {}

    public static function local(string $baseUrl, string $apiKey, bool $verifyTls = true, ?string $networkPath = null): self
    {
        return new self(rtrim($baseUrl, '/').self::path($networkPath), $apiKey, $verifyTls, (int) config('unifi.timeout', 20));
    }

    public static function cloud(string $consoleId, string $apiKey, ?string $networkPath = null): self
    {
        $base = rtrim((string) config('unifi.cloud_base_url', 'https://api.ui.com'), '/');

        return new self($base.'/v1/connector/consoles/'.rawurlencode($consoleId).self::path($networkPath), $apiKey, true, (int) config('unifi.timeout', 20));
    }

    public static function forConsole(UnifiConsole $console): self
    {
        return $console->mode === UnifiConsole::MODE_CLOUD
            ? self::cloud((string) $console->console_id, $console->api_key, $console->network_path)
            : self::local((string) $console->base_url, $console->api_key, $console->verify_tls, $console->network_path);
    }

    /** null → Standard „/proxy/network“; "" → kein Präfix (selbst gehostete Controller) */
    protected static function path(?string $networkPath): string
    {
        if ($networkPath === null) {
            return '/proxy/network';
        }
        $networkPath = trim($networkPath, '/');

        return $networkPath === '' ? '' : '/'.$networkPath;
    }

    public function networkBase(): string
    {
        return $this->networkBase;
    }

    /** Offizielle API, z. B. integration('v1/sites') */
    public function integration(string $path, array $query = []): Response
    {
        return $this->send('/integration/'.ltrim($path, '/'), $query);
    }

    /** Inoffizielle Controller-API, z. B. legacy('s/default/stat/device') */
    public function legacy(string $path, array $query = []): Response
    {
        return $this->send('/api/'.ltrim($path, '/'), $query);
    }

    /**
     * Alle Einträge einer Liste der offiziellen API (offset/limit/totalCount).
     *
     * @return array{status: int, items: list<array>, total: ?int, error: ?string}
     */
    public function integrationList(string $path, array $query = [], int $limit = 200, int $max = 5000): array
    {
        $items = [];
        $offset = 0;
        $total = null;
        do {
            $response = $this->integration($path, $query + ['offset' => $offset, 'limit' => $limit]);
            if ($response->failed()) {
                return ['status' => $response->status(), 'items' => $items, 'total' => $total, 'error' => self::errorOf($response)];
            }
            $body = $response->json() ?? [];
            $page = $body['data'] ?? [];
            $items = array_merge($items, $page);
            $total = $body['totalCount'] ?? $total;
            $offset += count($page);
        } while ($page !== [] && ($total === null || $offset < $total) && $offset < $max && count($page) >= $limit);

        return ['status' => 200, 'items' => $items, 'total' => $total ?? count($items), 'error' => null];
    }

    protected function send(string $path, array $query): Response
    {
        try {
            return $this->request()->get($this->networkBase.$path, $query);
        } catch (ConnectionException $e) {
            throw new UnifiConnectionException(__('UniFi-Konsole nicht erreichbar: :message', ['message' => $e->getMessage()]), 0, $e);
        }
    }

    protected function request(): PendingRequest
    {
        return Http::withHeaders(['X-API-Key' => $this->apiKey])
            ->acceptJson()
            ->timeout($this->timeout)
            ->connectTimeout(min(10, $this->timeout))
            ->withOptions(['verify' => $this->verifyTls])
            ->withUserAgent('Portflow/'.config('portflow.version'));
    }

    public static function errorOf(Response $response): string
    {
        $body = $response->json();
        $message = is_array($body) ? ($body['message'] ?? $body['error'] ?? $body['meta']['msg'] ?? null) : null;

        return trim(($response->status() ?: 'Verbindung').' '.($message ?: $response->reason()));
    }
}
