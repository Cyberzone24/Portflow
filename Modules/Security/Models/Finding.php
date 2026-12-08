<?php

namespace Modules\Security\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Network\Models\Concerns\BelongsToCustomer;

/** Sicherheitsbefund aus Regelwerk oder Scan; über (Kunde, Regel, Fingerprint) eindeutig und wiedererkennbar */
class Finding extends Model
{
    use BelongsToCustomer, HasUuids;

    protected $table = 'security_findings';

    public const SEVERITIES = ['critical' => 'Kritisch', 'high' => 'Hoch', 'medium' => 'Mittel', 'low' => 'Niedrig', 'info' => 'Info'];

    public const STATUSES = ['open' => 'Offen', 'accepted' => 'Akzeptiert', 'fixed' => 'Behoben'];

    protected $fillable = [
        'customer_id', 'site_id', 'source', 'rule', 'rule_version', 'fingerprint', 'severity', 'title', 'details',
        'subject_type', 'subject_id', 'subject_label', 'host', 'service', 'cve', 'data', 'status',
        'accepted_reason', 'accepted_until', 'accepted_by', 'accepted_at', 'first_seen_at', 'last_seen_at', 'fixed_at',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array', 'rule_version' => 'integer', 'accepted_until' => 'date', 'accepted_at' => 'datetime',
            'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'fixed_at' => 'datetime',
        ];
    }

    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }

    /** Sortierung nach Schweregrad (kritisch zuerst) */
    public function scopeOrderBySeverity(Builder $query): Builder
    {
        return $query->orderByRaw("case severity when 'critical' then 0 when 'high' then 1 when 'medium' then 2 when 'low' then 3 else 4 end");
    }

    public static function rank(string $severity): int
    {
        return array_search($severity, array_keys(self::SEVERITIES), true) ?: 0;
    }
}
