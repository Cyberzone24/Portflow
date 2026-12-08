<?php

namespace Modules\Sensors\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Network\Models\Concerns\BelongsToCustomer;

/** Ergebnis eines Schwachstellen-Scans für einen Dienst: Softwareversion (CPE) oder Nuclei-Treffer */
class VulnObservation extends Model
{
    use BelongsToCustomer;

    public $timestamps = false;

    protected $fillable = ['customer_id', 'site_id', 'job_id', 'ip', 'port', 'proto', 'kind', 'cpe', 'product', 'version', 'template', 'name', 'severity', 'cves', 'matched_at', 'data', 'observed_at'];

    protected function casts(): array
    {
        return ['cves' => 'array', 'data' => 'array', 'observed_at' => 'datetime', 'port' => 'integer'];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(SensorJob::class);
    }
}
