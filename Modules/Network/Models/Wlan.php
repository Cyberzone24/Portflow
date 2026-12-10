<?php

namespace Modules\Network\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Customers\Models\Site;
use Modules\Network\Models\Concerns\BelongsToCustomer;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** WLAN (SSID) mit Sicherheitseinstellungen */
class Wlan extends Model
{
    use BelongsToCustomer, HasUuids, LogsActivity;

    public const SECURITY = ['open' => 'Offen', 'wep' => 'WEP', 'wpa_personal' => 'WPA Personal (PSK)', 'wpa_enterprise' => 'WPA Enterprise (802.1X)'];

    public const PROTOCOLS = ['wpa1' => 'WPA', 'wpa2' => 'WPA2', 'wpa3' => 'WPA3', 'wpa2_wpa3' => 'WPA2/WPA3'];

    protected $fillable = [
        'customer_id', 'site_id', 'vlan_id', 'ssid', 'security', 'protocol', 'encryption', 'is_guest', 'client_isolation',
        'hidden', 'enabled', 'band', 'description', 'source', 'external_id', 'observed_at',
    ];

    protected function casts(): array
    {
        return ['is_guest' => 'boolean', 'client_isolation' => 'boolean', 'hidden' => 'boolean', 'enabled' => 'boolean', 'observed_at' => 'datetime'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logExcept(['observed_at'])->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('network');
    }

    public function vlan(): BelongsTo
    {
        return $this->belongsTo(Vlan::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** Kurzbeschreibung der Absicherung, z. B. „WPA2 Personal (PSK) · TKIP“ */
    public function securityLabel(): string
    {
        if ($this->security === 'open' || $this->security === 'wep') {
            return __(self::SECURITY[$this->security]);
        }
        $label = trim((self::PROTOCOLS[$this->protocol] ?? '').' '.str_replace('WPA ', '', self::SECURITY[$this->security] ?? $this->security));

        return $this->encryption && $this->encryption !== 'ccmp' ? $label.' · '.strtoupper($this->encryption) : $label;
    }
}
