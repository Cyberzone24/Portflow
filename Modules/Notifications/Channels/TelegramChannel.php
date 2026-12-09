<?php

namespace Modules\Notifications\Channels;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Modules\Notifications\Models\NotificationPreference;
use RuntimeException;

/** Telegram über die Bot-API (Bot-Token in der Konfiguration, Chat-ID je Benutzer) */
class TelegramChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        $token = config('notifications.telegram_bot_token');
        $chatId = NotificationPreference::for($notifiable)->telegram_chat_id;
        if (! $token || ! $chatId || ! method_exists($notification, 'toTelegram')) {
            return;
        }
        self::message($token, $chatId, $notification->toTelegram($notifiable));
    }

    /** @throws RuntimeException bei Fehlern der Bot-API (Queue wiederholt) */
    public static function message(string $token, string $chatId, string $html): void
    {
        $response = Http::timeout(15)->asJson()->post(rtrim((string) config('notifications.telegram_api'), '/')."/bot{$token}/sendMessage", [
            'chat_id' => $chatId, 'text' => mb_substr($html, 0, 4000), 'parse_mode' => 'HTML', 'disable_web_page_preview' => true,
        ]);
        if (! $response->successful() || ! $response->json('ok')) {
            // Token nie in Fehlermeldungen
            throw new RuntimeException('Telegram: '.($response->json('description') ?? 'HTTP '.$response->status()));
        }
    }
}
