<?php

namespace Modules\Notifications\Support;

/**
 * Ein Ereignis für die Benachrichtigung.
 *
 * level: minimal (Fehler, kritische Befunde), progress (Abweichungen, Zusammenfassung), all (alles Weitere)
 * customerId: Empfänger nur Benutzer mit Zugriff auf den Kunden; null = kundenübergreifend (dann Recht nötig)
 */
final class Alert
{
    /** @param  list<string>  $lines */
    public function __construct(
        public string $type,
        public string $level,
        public string $title,
        public array $lines = [],
        public ?string $customerId = null,
        public ?string $customerName = null,
        public ?string $url = null,
        public ?string $dedupeKey = null,
        public ?array $onlyUserIds = null,
        public ?string $permission = null,
    ) {}

    public function toArray(): array
    {
        return [
            'type' => $this->type, 'level' => $this->level, 'title' => $this->title, 'lines' => $this->lines,
            'customer_id' => $this->customerId, 'customer' => $this->customerName, 'url' => $this->url,
        ];
    }
}
