<?php

namespace Modules\Network\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fachliches Journal je Objekt („Dose 1.4/G.15 per CLI erfasst“, „Port 12: Profil Office → Gast“).
 * Ergänzt das technische Änderungsprotokoll (activity_log) um lesbare Vorgänge.
 */
class JournalEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['customer_id', 'subject_type', 'subject_id', 'user_id', 'source', 'action', 'message', 'data'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function record(Model $subject, string $customerId, string $source, string $action, string $message, array $data = []): self
    {
        return self::create([
            'customer_id' => $customerId,
            'subject_type' => class_basename($subject),
            'subject_id' => (string) $subject->getKey(),
            'user_id' => auth()->id(),
            'source' => $source,
            'action' => $action,
            'message' => $message,
            'data' => $data ?: null,
        ]);
    }
}
