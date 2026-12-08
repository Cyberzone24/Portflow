<?php

namespace Modules\Sensors\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** Scan-Richtlinie je Kunde bzw. Standort: Ausschlüsse, Zeitfenster, Rate-Limit */
class ScanPolicy extends Model
{
    use LogsActivity;

    protected $fillable = ['customer_id', 'site_id', 'exclusions', 'window_start', 'window_end', 'max_rate', 'top_ports'];

    protected function casts(): array
    {
        return ['exclusions' => 'array', 'max_rate' => 'integer', 'top_ports' => 'integer'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('sensors');
    }

    /** Liegt der Zeitpunkt im Scan-Fenster? Ohne Fenster immer; Fenster über Mitternacht (22:00–05:00) erlaubt. */
    public function inWindow(?\DateTimeInterface $at = null): bool
    {
        if (! $this->window_start || ! $this->window_end) {
            return true;
        }
        $now = ($at ? Carbon::instance($at) : now())->format('H:i:s');
        $start = substr($this->window_start, 0, 8);
        $end = substr($this->window_end, 0, 8);

        return $start <= $end ? ($now >= $start && $now < $end) : ($now >= $start || $now < $end);
    }
}
