<?php

namespace Modules\Notifications\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Benachrichtigungseinstellung je Benutzer (DEV: Stufe in users.settings) */
class NotificationPreference extends Model
{
    public const LEVELS = ['off' => 'Aus', 'minimal' => 'Minimal (Fehler, kritische Befunde)', 'progress' => 'Fortschritt (zusätzlich Abweichungen, Tageszusammenfassung)', 'all' => 'Alles'];

    protected $fillable = ['user_id', 'level', 'mail', 'telegram', 'telegram_chat_id', 'daily_summary', 'customer_ids'];

    protected function casts(): array
    {
        return ['mail' => 'boolean', 'telegram' => 'boolean', 'daily_summary' => 'boolean', 'customer_ids' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Einstellung des Benutzers oder die Vorgabe (nicht gespeichert) */
    public static function for(User $user): self
    {
        return self::query()->firstWhere('user_id', $user->id)
            ?? new self(['user_id' => $user->id, 'level' => config('notifications.default_level', 'minimal'), 'mail' => true, 'telegram' => false, 'daily_summary' => true]);
    }

    public static function weight(string $level): int
    {
        return ['off' => 0, 'minimal' => 1, 'progress' => 2, 'all' => 3][$level] ?? 1;
    }

    public function allows(string $eventLevel): bool
    {
        $mine = self::weight($this->level);

        return $mine > 0 && $mine >= self::weight($eventLevel);
    }

    public function coversCustomer(?string $customerId): bool
    {
        return $customerId === null || $this->customer_ids === null || $this->customer_ids === [] || in_array($customerId, $this->customer_ids, true);
    }
}
