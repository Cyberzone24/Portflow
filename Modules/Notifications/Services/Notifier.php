<?php

namespace Modules\Notifications\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\Models\NotificationPreference;
use Modules\Notifications\Models\NotificationState;
use Modules\Notifications\Notifications\PortflowAlert;
use Modules\Notifications\Support\Alert;

/** Empfänger bestimmen (Stufe, Kundenzugriff, Kundenfilter, Recht), entprellen, versenden */
class Notifier
{
    /** @return int Anzahl Empfänger */
    public function send(Alert $alert): int
    {
        if ($alert->dedupeKey && ! $this->claimDebounce($alert->dedupeKey)) {
            return 0;
        }
        $users = $this->recipients($alert);
        if ($users->isNotEmpty()) {
            Notification::send($users, PortflowAlert::from($alert));
        }

        return $users->count();
    }

    /** @return Collection<int, User> */
    public function recipients(Alert $alert): Collection
    {
        $users = User::query()->active()->when($alert->onlyUserIds !== null, fn ($q) => $q->whereIn('id', $alert->onlyUserIds))->get();
        $prefs = NotificationPreference::query()->whereIn('user_id', $users->pluck('id'))->get()->keyBy('user_id');
        $assigned = $alert->customerId
            ? DB::table('customer_user')->where('customer_id', $alert->customerId)->pluck('user_id')->flip()
            : collect();

        return $users->filter(function (User $u) use ($alert, $prefs, $assigned) {
            $p = $prefs->get($u->id) ?? NotificationPreference::for($u);
            if (! $p->allows($alert->level) || ! $p->coversCustomer($alert->customerId)) {
                return false;
            }
            if ($alert->permission && ! $u->can($alert->permission)) {
                return false;
            }

            return ! $alert->customerId || $u->seesAllCustomers() || $assigned->has($u->id);
        })->values();
    }

    /** Gleicher Schlüssel innerhalb der Entprellzeit: nicht erneut senden */
    private function claimDebounce(string $key): bool
    {
        $stateKey = 'debounce:'.mb_substr($key, 0, 170);
        $state = NotificationState::query()->find($stateKey);
        if ($state && $state->updated_at?->gt(now()->subMinutes((int) config('notifications.debounce_minutes', 60)))) {
            return false;
        }
        NotificationState::put($stateKey, ['at' => now()->toIso8601String()]);

        return true;
    }
}
