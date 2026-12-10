<?php

namespace Modules\Security\Checks\Rules;

use Illuminate\Support\Facades\DB;
use Modules\Security\Checks\CheckContext;

/**
 * Firmware älter als die neueste, die Portflow für dasselbe Modell kennt (über alle Kunden).
 * Ersetzt keinen CVE-Abgleich, zeigt aber vergessene Updates zuverlässig.
 */
class FirmwareBehind extends BaseRule
{
    public function key(): string
    {
        return 'device.firmware_behind';
    }

    public function severity(): string
    {
        return 'medium';
    }

    public function name(): string
    {
        return __('Firmware veraltet');
    }

    public function description(): string
    {
        return __('Infrastrukturgerät hat eine ältere Firmware als andere Geräte desselben Modells (kundenübergreifend).');
    }

    public function evaluate(CheckContext $context, array $options): iterable
    {
        $newest = self::newest();
        foreach ($context->infrastructure() as $device) {
            $version = self::comparable($device->firmware);
            $key = self::modelKey($device);
            if (! $version || ! $key || ! isset($newest[$key]) || version_compare($version, $newest[$key], '>=')) {
                continue;
            }
            yield [
                'fingerprint' => $device->id,
                'title' => "{$device->name}: Firmware {$device->firmware} veraltet",
                'details' => __('Für :model ist Firmware :key bekannt.', ['model' => $device->model, 'key' => $newest[$key]]),
                'subject' => $device,
                'site_id' => $device->site_id,
                'host' => $device->mgmt_ip,
                'data' => ['firmware' => $device->firmware, 'newest' => $newest[$key], 'model' => $device->model],
            ];
        }
    }

    /** Neueste bekannte Version je Modell */
    public static function newest(): array
    {
        $out = [];
        $rows = DB::table('devices')->whereNotNull('firmware')->whereNotNull('model')
            ->whereIn('type', config('network.infrastructure_types'))
            ->distinct()->get(['manufacturer', 'model', 'firmware']);
        foreach ($rows as $row) {
            $key = self::modelKey($row);
            $version = self::comparable($row->firmware);
            if ($key && $version && (! isset($out[$key]) || version_compare($version, $out[$key], '>'))) {
                $out[$key] = $version;
            }
        }

        return $out;
    }

    /** Vergleichbarer Teil der Version: „v7.1.66.15283-beta“ → „7.1.66.15283“ */
    public static function comparable(?string $firmware): ?string
    {
        return $firmware && preg_match('/(\d+(?:\.\d+)+)/', $firmware, $m) ? $m[1] : null;
    }

    private static function modelKey(object $device): ?string
    {
        return $device->model ? mb_strtolower(trim(($device->manufacturer ?? '').'|'.$device->model)) : null;
    }
}
