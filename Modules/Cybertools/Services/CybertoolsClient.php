<?php

namespace Modules\Cybertools\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Client für die Token-API von Cybertools (/api/v1, siehe docs/API.md in Cybertools).
 * Wiederholt bei 429, 5xx und Verbindungsfehlern; 401/403/422 werden sofort gemeldet.
 */
class CybertoolsClient
{
    public function __construct(
        protected string $baseUrl,
        protected string $token,
        protected int $timeout = 20,
        protected array $retrySleepMs = [1000, 3000, 8000],
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (string) config('cybertools.url'),
            (string) config('cybertools.token'),
            (int) config('cybertools.timeout', 20),
            (array) config('cybertools.retry_sleep_ms', [1000, 3000, 8000]),
        );
    }

    /**
     * Alle Seiten einer Liste abrufen und jeden Eintrag an $handle geben.
     *
     * @param  callable(array): void  $handle
     * @return array{server_time: ?string, count: int}
     */
    public function each(string $resource, array $query, callable $handle): array
    {
        $page = 1;
        $serverTime = null;
        $count = 0;
        do {
            $body = $this->get($resource, $query + ['page' => $page, 'per_page' => (int) config('cybertools.per_page', 200)]);
            // Zeitpunkt der ersten Seite: alles danach Geänderte kommt beim nächsten Lauf (Doku Cybertools)
            $serverTime ??= $body['meta']['server_time'] ?? null;
            foreach ($body['data'] ?? [] as $item) {
                $handle($item);
                $count++;
            }
            $page = $body['meta']['next_page'] ?? null;
        } while ($page !== null);

        return ['server_time' => $serverTime, 'count' => $count];
    }

    public function get(string $path, array $query = []): array
    {
        return $this->send('get', $path, $query);
    }

    public function customer(int|string $idOrNumber): array
    {
        return $this->get('customers/'.rawurlencode((string) $idOrNumber))['data'] ?? [];
    }

    /** Doku-Link anlegen oder ändern (eindeutig über Zugang + external_key) */
    public function putDocumentationLink(int $customerId, string $externalKey, string $title, string $url): array
    {
        return $this->send('put', 'documentation-links', [
            'customer_id' => $customerId,
            'external_key' => $externalKey,
            'title' => $title,
            'url' => $url,
        ]);
    }

    public function deleteDocumentationLink(string $externalKey): array
    {
        return $this->send('delete', 'documentation-links', ['external_key' => $externalKey]);
    }

    protected function send(string $method, string $path, array $data = []): array
    {
        try {
            $response = $this->request()->{$method}(ltrim($path, '/'), $data);
        } catch (ConnectionException $e) {
            throw new CybertoolsException(__('Cybertools nicht erreichbar: :message', ['message' => $e->getMessage()]), null, $e);
        }

        if ($response->failed()) {
            throw new CybertoolsException($this->describe($response), $response->status());
        }

        return $response->json() ?? [];
    }

    protected function request(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl.'/api/v1/')
            ->withToken($this->token)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->connectTimeout(min(10, $this->timeout))
            ->withUserAgent('Portflow/'.config('portflow.version'))
            ->retry(
                count($this->retrySleepMs) + 1,
                fn (int $attempt) => $this->retrySleepMs[$attempt - 1] ?? 0,
                fn (\Throwable $e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && ($e->response->status() === 429 || $e->response->serverError())),
                throw: false,
            );
    }

    protected function describe(Response $response): string
    {
        $message = $response->json('message') ?: $response->reason();

        return match ($response->status()) {
            401 => __('Cybertools: Token ungültig oder gesperrt (401).'),
            403 => __('Cybertools: Dem Token fehlt ein Recht (403): :message', ['message' => $message]),
            429 => __('Cybertools: Zu viele Anfragen (429).'),
            default => __('Cybertools antwortet mit :status: :message', ['status' => $response->status(), 'message' => $message]),
        };
    }
}
