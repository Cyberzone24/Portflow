<?php

namespace Modules\Security\Checks\Rules;

use Modules\Security\Checks\CheckContext;

/** Unverschlüsselte bzw. veraltete Dienste aus dem Discovery-Scan; HTTP-Management an Infrastrukturgeräten */
class ScanInsecureService extends BaseRule
{
    /** Port → [Bezeichnung, Schweregrad] */
    public const INSECURE = [
        21 => ['FTP (unverschlüsselt)', 'medium'],
        23 => ['Telnet (unverschlüsselt)', 'high'],
        69 => ['TFTP', 'medium'],
        512 => ['rexec', 'high'],
        513 => ['rlogin', 'high'],
        514 => ['rsh', 'high'],
        2323 => ['Telnet (alternativ)', 'high'],
    ];

    public function key(): string
    {
        return 'scan.insecure_service';
    }

    public function severity(): string
    {
        return 'high';
    }

    public function name(): string
    {
        return __('Unsicherer Dienst (Scan)');
    }

    public function description(): string
    {
        return __('Telnet, FTP, r-Dienste o. ä. sind erreichbar; Infrastrukturgeräte bieten ihr Management über unverschlüsseltes HTTP an.');
    }

    public function evaluate(CheckContext $context, array $options): iterable
    {
        $infra = $context->infrastructure()->keyBy('id');
        foreach ($context->scanHosts() as $host) {
            $device = $host->device_id ? $infra->get($host->device_id) : null;
            foreach ($host->services ?? [] as $s) {
                if (($s['proto'] ?? 'tcp') !== 'tcp') {
                    continue;
                }
                $port = (int) $s['port'];
                [$label, $severity] = self::INSECURE[$port] ?? [null, null];
                $label = $label ? __($label) : null;
                if (! $label && $device && in_array($port, [80, 8080], true)) {
                    [$label, $severity] = [__('Management über HTTP'), 'medium'];
                }
                if (! $label) {
                    continue;
                }
                $name = $device?->name ?? ($host->hostname ?: $host->ip);
                yield [
                    'fingerprint' => "{$host->ip}:{$port}",
                    'severity' => $severity,
                    'title' => __(':name: :label auf Port :port', ['name' => $name, 'label' => $label, 'port' => $port]),
                    'details' => trim(implode(' ', array_filter([$s['product'] ?? null, $s['version'] ?? null]))) ?: null,
                    'subject' => $device,
                    'subject_type' => $device ? null : 'ScanHost',
                    'subject_id' => $device ? null : (string) $host->id,
                    'subject_label' => $name,
                    'site_id' => $host->site_id,
                    'host' => $host->ip,
                    'service' => "tcp/{$port}",
                ];
            }
        }
    }
}
