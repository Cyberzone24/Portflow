<?php

namespace Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Labels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Validation\Rule;
use Modules\Customers\Models\Customer;
use Modules\Notifications\Channels\TelegramChannel;
use Modules\Notifications\Models\NotificationPreference;
use Modules\Notifications\Notifications\PortflowAlert;
use Modules\Notifications\Support\Alert;
use Throwable;

/** Eigene Benachrichtigungen: Einstellungen, Test, Eingang in der Oberfläche */
class NotificationController extends Controller
{
    public function settings(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->settingsJson(NotificationPreference::for($request->user()), $request)]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'level' => ['required', Rule::in(array_keys(NotificationPreference::LEVELS))],
            'mail' => ['sometimes', 'boolean'],
            'telegram' => ['sometimes', 'boolean'],
            'telegram_chat_id' => ['nullable', 'string', 'max:32', 'regex:/^-?\d{1,20}$|^@[A-Za-z0-9_]{5,32}$/'],
            'daily_summary' => ['sometimes', 'boolean'],
            'customer_ids' => ['nullable', 'array'],
            'customer_ids.*' => ['uuid', Rule::exists('customers', 'id')],
        ]);
        if (! empty($data['telegram']) && empty($data['telegram_chat_id'])) {
            return response()->json(['message' => __('Für Telegram ist eine Chat-ID nötig.'), 'errors' => ['telegram_chat_id' => [__('Chat-ID fehlt.')]]], 422);
        }
        // Nur Kunden, die der Benutzer sehen darf
        if (! empty($data['customer_ids']) && ! $user->seesAllCustomers()) {
            $data['customer_ids'] = array_values(array_intersect($data['customer_ids'], $user->customers()->pluck('customers.id')->all()));
        }
        $data['customer_ids'] = ($data['customer_ids'] ?? null) ?: null;
        $prefs = NotificationPreference::query()->updateOrCreate(['user_id' => $user->id], $data);

        return response()->json(['data' => $this->settingsJson($prefs, $request)]);
    }

    /** Testnachricht über einen Kanal sofort senden (ohne Warteschlange), Fehler direkt zurück */
    public function test(Request $request): JsonResponse
    {
        $channel = $request->validate(['channel' => ['required', Rule::in(['mail', 'telegram'])]])['channel'];
        $user = $request->user();
        $prefs = NotificationPreference::for($user);
        $notification = PortflowAlert::from(new Alert('test', 'minimal', __('Testnachricht von Portflow'), [__('Die Benachrichtigung über diesen Kanal funktioniert.')], url: '/customers'));
        try {
            if ($channel === 'mail') {
                if (! $user->email) {
                    return response()->json(['message' => __('Für dein Konto ist keine Mailadresse hinterlegt.')], 422);
                }
                $user->notifyNow($notification, ['mail']);
            } else {
                if (! config('notifications.telegram_bot_token') || ! $prefs->telegram_chat_id) {
                    return response()->json(['message' => config('notifications.telegram_bot_token') ? __('Keine Telegram-Chat-ID gespeichert.') : __('Telegram ist auf diesem Server nicht eingerichtet (TELEGRAM_BOT_TOKEN).')], 422);
                }
                $user->notifyNow($notification, [TelegramChannel::class]);
            }
        } catch (Throwable $e) {
            return response()->json(['message' => __('Versand fehlgeschlagen: :message', ['message' => $e->getMessage()])], 502);
        }

        return response()->json(['message' => __('Testnachricht gesendet.')]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $page = $user->notifications()->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            ->paginate(min((int) $request->query('per_page', 30), 100));

        return response()->json([
            'data' => collect($page->items())->map(fn (DatabaseNotification $n) => $n->data + [
                'id' => $n->id, 'read_at' => $n->read_at?->toIso8601String(), 'created_at' => $n->created_at?->toIso8601String(),
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'unread' => $user->unreadNotifications()->count()],
        ]);
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $request->user()->notifications()->whereKey($id)->update(['read_at' => now()]);

        return response()->json(['unread' => $request->user()->unreadNotifications()->count()]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['unread' => 0]);
    }

    private function settingsJson(NotificationPreference $p, Request $request): array
    {
        $user = $request->user();

        return [
            'level' => $p->level, 'mail' => $p->mail, 'telegram' => $p->telegram, 'telegram_chat_id' => $p->telegram_chat_id,
            'daily_summary' => $p->daily_summary, 'customer_ids' => $p->customer_ids ?? [],
            'levels' => Labels::tr(NotificationPreference::LEVELS),
            'email' => $user->email,
            'channels' => ['mail' => (bool) config('notifications.mail'), 'telegram' => (bool) config('notifications.telegram_bot_token')],
            'daily_at' => config('notifications.daily_at'),
            'customers' => Customer::query()->visibleTo($user)->whereNull('archived_at')->orderBy('name')->get(['id', 'name']),
        ];
    }
}
