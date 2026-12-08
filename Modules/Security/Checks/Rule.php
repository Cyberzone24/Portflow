<?php

namespace Modules\Security\Checks;

/**
 * Prüfregel über die Netzwerkdokumentation eines Kunden.
 *
 * evaluate() liefert je Treffer ein Array:
 *   fingerprint (Pflicht, stabil über Läufe), title (Pflicht), details, severity (sonst Regel-Standard),
 *   subject (Model) bzw. subject_type/subject_id, subject_label, site_id, host, service, data
 */
interface Rule
{
    /** Schlüssel, z. B. „wlan.open“ */
    public function key(): string;

    /** Version: steigt, wenn sich die Logik ändert (steht am Befund) */
    public function version(): int;

    /** Standard-Schweregrad: info, low, medium, high, critical */
    public function severity(): string;

    public function name(): string;

    public function description(): string;

    /** Einstellbare Optionen mit Standardwerten */
    public function defaults(): array;

    /** @return iterable<array> */
    public function evaluate(CheckContext $context, array $options): iterable;
}
