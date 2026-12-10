<?php

namespace Modules\Notifications\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Notifications\Channels\TelegramChannel;
use Modules\Notifications\Models\NotificationPreference;
use Modules\Notifications\Support\Alert;

/** Eine Benachrichtigung über alle Kanäle des Benutzers: Oberfläche immer, Mail und Telegram nach Einstellung */
class PortflowAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 300];

    public function __construct(public array $alert) {}

    public static function from(Alert $alert): self
    {
        return new self($alert->toArray());
    }

    public function via(object $notifiable): array
    {
        $prefs = NotificationPreference::for($notifiable);
        $channels = ['database'];
        if ($prefs->mail && $notifiable->email && config('notifications.mail')) {
            $channels[] = 'mail';
        }
        if ($prefs->telegram && $prefs->telegram_chat_id && config('notifications.telegram_bot_token')) {
            $channels[] = TelegramChannel::class;
        }

        return $channels;
    }

    public function toArray(object $notifiable): array
    {
        return $this->alert;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $a = $this->alert;
        $mail = (new MailMessage)->subject('[Portflow] '.($a['customer'] ? "{$a['customer']}: " : '').$a['title'])->greeting($a['title']);
        if ($a['customer']) {
            $mail->line("Kunde: {$a['customer']}");
        }
        foreach ($a['lines'] as $line) {
            $mail->line($line);
        }
        if ($a['url']) {
            $mail->action(__('In Portflow öffnen'), self::absolute($a['url']));
        }

        return $mail->salutation(__('Einstellungen: Portflow → Konto → Benachrichtigungen'));
    }

    public function toTelegram(object $notifiable): string
    {
        $a = $this->alert;
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_HTML5);
        $text = '<b>'.$e($a['title']).'</b>'.($a['customer'] ? "\n".$e($a['customer']) : '');
        foreach ($a['lines'] as $line) {
            $text .= "\n".$e($line);
        }
        if ($a['url']) {
            $text .= "\n".'<a href="'.$e(self::absolute($a['url'])).'">'.$e(__('In Portflow öffnen')).'</a>';
        }

        return $text;
    }

    public static function absolute(string $url): string
    {
        return str_starts_with($url, 'http') ? $url : rtrim((string) config('app.url'), '/').$url;
    }
}
