<?php

namespace Modules\Security\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Customers\Models\Customer;
use Modules\Sensors\Models\VulnObservation;
use RuntimeException;

/**
 * CVEs zu Softwareversionen aus der NVD (CVE-API 2.0, virtualMatchString). Die NVD findet Kandidaten auch über
 * Versionsbereiche; Portflow prüft jeden Treffer lokal nach (Hersteller, Produkt, Version bzw. Bereich) und verwirft
 * Einträge, die nur „alle Versionen“ angeben. Ergebnisse liegen kundenübergreifend in cve_cache.
 *
 * Die Regeln lesen nur den Cache; Abfragen laufen im Queue-Job vor der Prüfung (RunSecurityChecks).
 */
class CveLookup
{
    private const SEVERITY = ['CRITICAL' => 'critical', 'HIGH' => 'high', 'MEDIUM' => 'medium', 'LOW' => 'low', 'NONE' => 'info'];

    private ?float $lastRequest = null;

    /** CVEs aus dem Cache (null = noch nicht abgefragt oder Abfrage gescheitert) */
    public function cached(string $nmapCpe): ?array
    {
        $cpe = Cpe::fromNmap($nmapCpe);
        if (! $cpe) {
            return null;
        }
        $row = DB::table('cve_cache')->where('cpe', $cpe['query'])->where('ok', true)->first();

        return $row ? json_decode($row->cves ?? '[]', true) : null;
    }

    /** Fehlende oder veraltete Einträge für die Versionen eines Kunden abfragen; liefert die Zahl der Abfragen */
    public function refreshCustomer(Customer $customer, ?int $budgetSeconds = null): int
    {
        if (! config('security.cve.enabled')) {
            return 0;
        }
        $cpes = VulnObservation::query()->where('customer_id', $customer->id)->where('kind', 'cpe')->distinct()->pluck('cpe')->all();

        return $this->refresh($cpes, $budgetSeconds);
    }

    /** @param  list<string>  $nmapCpes */
    public function refresh(array $nmapCpes, ?int $budgetSeconds = null): int
    {
        $deadline = microtime(true) + ($budgetSeconds ?? (int) config('security.cve.budget_seconds', 900));
        $queries = collect($nmapCpes)->map(fn ($c) => Cpe::fromNmap((string) $c))->filter()->keyBy('query');
        if ($queries->isEmpty()) {
            return 0;
        }
        $fresh = DB::table('cve_cache')->whereIn('cpe', $queries->keys()->all())
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('ok', true)->where('fetched_at', '>', now()->subDays((int) config('security.cve.cache_days', 7))))
                ->orWhere(fn ($q) => $q->where('ok', false)->where('fetched_at', '>', now()->subHours((int) config('security.cve.retry_failed_hours', 6)))))
            ->pluck('cpe')->all();

        $done = 0;
        foreach ($queries->except($fresh) as $query => $cpe) {
            if (microtime(true) > $deadline) {
                break;
            }
            try {
                [$total, $cves] = $this->fetch($cpe);
                $this->store($query, true, $total, $cves, null);
            } catch (RuntimeException $e) {
                Log::warning("CVE-Abfrage für {$query} gescheitert: {$e->getMessage()}");
                $this->store($query, false, 0, null, mb_substr($e->getMessage(), 0, 500));
            }
            $done++;
        }

        return $done;
    }

    /**
     * Alle CVEs der NVD zur Version, lokal nachgeprüft, nach Schwere sortiert.
     *
     * @return array{0: int, 1: list<array>}
     */
    public function fetch(array $cpe): array
    {
        $cves = [];
        $total = 0;
        $start = 0;
        do {
            $page = $this->request(['virtualMatchString' => $cpe['query'], 'resultsPerPage' => 2000, 'startIndex' => $start]);
            $total = (int) ($page['totalResults'] ?? 0);
            foreach ($page['vulnerabilities'] ?? [] as $item) {
                $cve = $item['cve'] ?? [];
                if (($cve['vulnStatus'] ?? '') === 'Rejected' || ! $this->affects($cve, $cpe)) {
                    continue;
                }
                $cves[] = $this->summarize($cve);
            }
            $start += (int) ($page['resultsPerPage'] ?? 0);
        } while ($start < $total && ($page['resultsPerPage'] ?? 0) > 0 && $start < 10000);

        usort($cves, fn ($a, $b) => [$b['kev'], $b['score'] ?? -1] <=> [$a['kev'], $a['score'] ?? -1]);

        return [$total, array_slice($cves, 0, 500)];
    }

    private function affects(array $cve, array $cpe): bool
    {
        foreach ($cve['configurations'] ?? [] as $config) {
            foreach ($config['nodes'] ?? [] as $node) {
                if ($node['negate'] ?? false) {
                    continue;
                }
                foreach ($node['cpeMatch'] ?? [] as $match) {
                    if (Cpe::matches($match, $cpe)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** Kurzform: ID, CVSS (3.1 vor 3.0 vor 4.0 vor 2, primäre Quelle bevorzugt), KEV-Eintrag, Kurzbeschreibung */
    private function summarize(array $cve): array
    {
        $metric = null;
        foreach (['cvssMetricV31', 'cvssMetricV30', 'cvssMetricV40', 'cvssMetricV2'] as $key) {
            $list = $cve['metrics'][$key] ?? [];
            if ($list) {
                $metric = collect($list)->firstWhere('type', 'Primary') ?? $list[0];
                break;
            }
        }
        $severity = $metric['cvssData']['baseSeverity'] ?? $metric['baseSeverity'] ?? null;
        $summary = collect($cve['descriptions'] ?? [])->firstWhere('lang', 'en')['value'] ?? '';

        return [
            'id' => (string) ($cve['id'] ?? ''),
            'score' => isset($metric['cvssData']['baseScore']) ? (float) $metric['cvssData']['baseScore'] : null,
            'severity' => self::SEVERITY[strtoupper((string) $severity)] ?? 'info',
            'vector' => $metric['cvssData']['vectorString'] ?? null,
            'kev' => isset($cve['cisaExploitAdd']),
            'published' => isset($cve['published']) ? substr((string) $cve['published'], 0, 10) : null,
            'summary' => mb_substr(trim(preg_replace('/\s+/', ' ', $summary)), 0, 300),
        ];
    }

    private function request(array $query): array
    {
        $key = config('security.cve.api_key');
        for ($attempt = 1; ; $attempt++) {
            $this->pace((bool) $key);
            try {
                $response = Http::timeout(60)->acceptJson()->withHeaders($key ? ['apiKey' => $key] : [])
                    ->get((string) config('security.cve.url'), $query);
            } catch (\Throwable $e) {
                throw new RuntimeException(__('NVD nicht erreichbar: :message', ['message' => $e->getMessage()]), 0, $e);
            }
            // Ratenlimit (403/429) bzw. Überlast (503): warten und erneut versuchen
            if (in_array($response->status(), [403, 429, 503], true) && $attempt < 3) {
                sleep((int) config('security.cve.backoff_seconds', 35));

                continue;
            }
            if (! $response->successful()) {
                throw new RuntimeException(__('NVD antwortet mit HTTP :status: :message', ['status' => $response->status(), 'message' => mb_substr((string) ($response->header('message') ?: $response->body()), 0, 200)]));
            }

            return (array) $response->json();
        }
    }

    /** Ratenlimit der NVD einhalten: ohne Schlüssel 5 Anfragen je 30 s, mit Schlüssel 50 */
    private function pace(bool $withKey): void
    {
        $interval = config('security.cve.request_interval') ?? ($withKey ? 0.7 : 6.5);
        if ($this->lastRequest !== null && ($wait = $this->lastRequest + (float) $interval - microtime(true)) > 0) {
            usleep((int) ($wait * 1_000_000));
        }
        $this->lastRequest = microtime(true);
    }

    private function store(string $query, bool $ok, int $total, ?array $cves, ?string $error): void
    {
        $values = ['ok' => $ok, 'total' => $total, 'cves' => $cves === null ? null : json_encode($cves), 'error' => $error, 'fetched_at' => now()];
        if (! $ok && DB::table('cve_cache')->where('cpe', $query)->where('ok', true)->exists()) {
            // Ältere gültige Daten behalten, nur den Fehler vermerken
            $values = ['error' => $error];
        }
        DB::table('cve_cache')->updateOrInsert(['cpe' => $query], $values);
    }
}
