<?php

namespace Modules\Security\Checks\Rules;

use App\Support\Mac;
use Modules\Security\Checks\CheckContext;

/** Discovery fand einen Host, der weder dokumentiert noch als Client bekannt ist */
class ScanUnknownHost extends BaseRule
{
    public function key(): string
    {
        return 'scan.unknown_host';
    }

    public function severity(): string
    {
        return 'low';
    }

    public function name(): string
    {
        return __('Unbekannter Host (Scan)');
    }

    public function description(): string
    {
        return __('Ein Discovery-Scan hat einen aktiven Host gefunden, der keinem dokumentierten Gerät, keinem beobachteten Client und keinem Inventargerät zugeordnet ist.');
    }

    public function defaults(): array
    {
        return ['max_age_days' => 14];
    }

    public function evaluate(CheckContext $context, array $options): iterable
    {
        $known = $context->knownMacs();
        $clientIps = $context->nodes()->pluck('ip')->filter()->flip()->all();
        $clientMacs = $context->nodes()->pluck('mac_address')->map(fn ($m) => Mac::normalize($m))->filter()->flip()->all();

        foreach ($context->scanHosts((int) ($options['max_age_days'] ?? 14)) as $host) {
            $mac = Mac::normalize($host->mac_address);
            if ($host->device_id || isset($clientIps[$host->ip]) || ($mac && (isset($known[$mac]) || isset($clientMacs[$mac])))) {
                continue;
            }
            $ports = collect($host->services ?? [])->map(fn ($s) => $s['port'].($s['service'] ? "/{$s['service']}" : ''))->all();
            yield [
                'fingerprint' => $mac ?? $host->ip,
                'title' => __('Unbekannter Host :host', ['host' => $host->hostname ? "{$host->hostname} ({$host->ip})" : $host->ip]),
                'details' => trim(($host->vendor ? __('Hersteller: :vendor. ', ['vendor' => $host->vendor]) : '').($ports ? __('Offene Ports: :ports', ['ports' => self::list($ports, 10)]) : __('Keine offenen Ports.'))),
                'subject_type' => 'ScanHost',
                'subject_id' => (string) $host->id,
                'subject_label' => $host->hostname ?: $host->ip,
                'site_id' => $host->site_id,
                'host' => $host->ip,
                'data' => ['mac' => $mac, 'vendor' => $host->vendor],
            ];
        }
    }
}
