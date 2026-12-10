<?php

namespace Modules\Security\Checks\Rules;

use Modules\Security\Checks\CheckContext;
use Modules\Security\Models\Finding;

/** Treffer von Nuclei (Web-Dienste) aus dem letzten Schwachstellen-Scan: ein Befund je Dienst und Template */
class VulnNuclei extends BaseRule
{
    public function key(): string
    {
        return 'vuln.nuclei';
    }

    public function severity(): string
    {
        return 'medium';
    }

    public function name(): string
    {
        return __('Schwachstelle im Web-Dienst (Nuclei)');
    }

    public function description(): string
    {
        return __('Nuclei hat auf einem Web-Dienst eine Schwachstelle, Fehlkonfiguration oder offen liegende Datei gefunden (nicht-invasive Templates).');
    }

    public function defaults(): array
    {
        return ['min_severity' => 'low'];
    }

    public function evaluate(CheckContext $context, array $options): iterable
    {
        $min = Finding::rank(in_array($options['min_severity'] ?? null, array_keys(Finding::SEVERITIES), true) ? $options['min_severity'] : 'low');
        $hosts = $context->scanHostsByIp();
        $devices = $context->devices()->keyBy('id');

        foreach ($context->vulnObservations('nuclei') as $o) {
            if (Finding::rank($o->severity ?? 'info') > $min) {
                continue;
            }
            $host = $hosts->get($o->ip);
            $device = $host?->device_id ? $devices->get($host->device_id) : null;
            $label = $device?->name ?? ($host?->hostname ?: $o->ip);

            yield [
                'source' => 'scan',
                'fingerprint' => "{$o->ip}:{$o->port}:{$o->template}",
                'severity' => $o->severity ?? 'info',
                'title' => "{$label}: {$o->name}",
                'details' => trim(implode(' – ', array_filter([$o->matched_at, $o->data['description'] ?? null]))) ?: null,
                'subject' => $device,
                'subject_type' => $device ? null : ($host ? 'ScanHost' : null),
                'subject_id' => $device ? null : ($host ? (string) $host->id : null),
                'subject_label' => $label,
                'site_id' => $o->site_id,
                'host' => $o->ip,
                'service' => $o->port ? "tcp/{$o->port}" : null,
                'cve' => $o->cves[0] ?? null,
                'data' => array_filter(['template' => $o->template, 'matched_at' => $o->matched_at, 'cves' => $o->cves, 'reference' => $o->data['reference'] ?? null]),
            ];
        }
    }
}
