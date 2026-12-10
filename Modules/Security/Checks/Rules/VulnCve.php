<?php

namespace Modules\Security\Checks\Rules;

use Modules\Security\Checks\CheckContext;
use Modules\Security\Models\Finding;
use Modules\Security\Services\CveLookup;

/**
 * Bekannte Schwachstellen (CVE) der Softwareversionen, die der Schwachstellen-Scan erkannt hat.
 * Ein Befund je Dienst (Host und Port) mit allen passenden CVEs; Schwere = höchste CVSS-Einstufung,
 * mindestens „hoch“, wenn eine CVE im CISA-Katalog aktiv ausgenutzter Lücken (KEV) steht.
 */
class VulnCve extends BaseRule
{
    /** Distributionspakete: Korrekturen werden oft zurückportiert, die Versionsnummer bleibt gleich */
    private const DISTRO = '/debian|ubuntu|deb\d|el\d|red ?hat|centos|rocky|alma|suse|alpine|raspbian/i';

    public function __construct(private CveLookup $lookup) {}

    public function key(): string
    {
        return 'vuln.cve';
    }

    public function severity(): string
    {
        return 'high';
    }

    public function name(): string
    {
        return __('Bekannte Schwachstellen (CVE)');
    }

    public function description(): string
    {
        return __('Erkannte Softwareversionen mit veröffentlichten Schwachstellen laut NVD. Versionsbasiert: Distributionen spielen Korrekturen oft zurück, dann ist der Dienst trotz alter Versionsnummer abgesichert – prüfen und ggf. begründet akzeptieren.');
    }

    public function defaults(): array
    {
        // Schwächere CVEs werden nicht gemeldet
        return ['min_severity' => 'medium'];
    }

    public function evaluate(CheckContext $context, array $options): iterable
    {
        $min = Finding::rank(in_array($options['min_severity'] ?? null, array_keys(Finding::SEVERITIES), true) ? $options['min_severity'] : 'medium');
        $hosts = $context->scanHostsByIp();
        $devices = $context->devices()->keyBy('id');

        foreach ($context->vulnObservations('cpe')->groupBy(fn ($o) => "{$o->ip}|{$o->proto}|{$o->port}") as $group) {
            $first = $group->first();
            $cves = $group->flatMap(fn ($o) => $this->lookup->cached($o->cpe) ?? [])
                ->filter(fn ($c) => Finding::rank($c['severity'] ?? 'info') <= $min || ($c['kev'] ?? false))
                ->unique('id')->sortByDesc(fn ($c) => [(int) ($c['kev'] ?? false), $c['score'] ?? -1])->values();
            if ($cves->isEmpty()) {
                continue;
            }

            $severity = $cves->map(fn ($c) => $c['severity'] ?? 'info')->sortBy(fn ($s) => Finding::rank($s))->first();
            $kev = $cves->where('kev', true)->count();
            if ($kev && Finding::rank($severity) > Finding::rank('high')) {
                $severity = 'high';
            }
            $host = $hosts->get($first->ip);
            $device = $host?->device_id ? $devices->get($host->device_id) : null;
            $label = $device?->name ?? ($host?->hostname ?: $first->ip);
            $software = trim(($first->product ?? '').' '.($first->version ?? '')) ?: $first->cpe;
            $service = $first->port ? "{$first->proto}/{$first->port}" : null;
            $backport = (bool) preg_match(self::DISTRO, (string) $first->version);

            $top = $cves->take(5)->map(fn ($c) => $c['id'].' ('.($c['score'] ?? '–').($c['kev'] ?? false ? ', aktiv ausgenutzt' : '').')')->all();
            yield [
                'source' => 'scan',
                'fingerprint' => "{$first->ip}:{$first->proto}/{$first->port}",
                'severity' => $severity,
                'title' => "{$label}: {$software} – {$cves->count()} bekannte Schwachstelle".($cves->count() === 1 ? '' : 'n'),
                'details' => self::list($top, 5).($cves->count() > 5 ? ' … (+'.($cves->count() - 5).')' : '')
                    .($kev ? __('. :kev davon im CISA-Katalog aktiv ausgenutzter Lücken', ['kev' => $kev]) : '')
                    .($backport ? __('. Distributionspaket: Korrekturen sind evtl. zurückportiert') : ''),
                'subject' => $device,
                'subject_type' => $device ? null : ($host ? 'ScanHost' : null),
                'subject_id' => $device ? null : ($host ? (string) $host->id : null),
                'subject_label' => $label,
                'site_id' => $first->site_id,
                'host' => $first->ip,
                'service' => $service,
                'cve' => $cves->first()['id'],
                'data' => [
                    'cpe' => $group->pluck('cpe')->unique()->values()->all(),
                    'software' => $software,
                    'total' => $cves->count(),
                    'kev' => $kev,
                    'backport_possible' => $backport,
                    'cves' => $cves->take(20)->map(fn ($c) => array_intersect_key($c, array_flip(['id', 'score', 'severity', 'kev', 'published', 'summary'])))->all(),
                ],
            ];
        }
    }
}
