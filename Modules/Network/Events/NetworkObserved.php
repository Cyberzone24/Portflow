<?php

namespace Modules\Network\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** Ein Abgleich (UniFi, SNMP, Sensor) hat Ist-Daten eines Kunden aktualisiert, z. B. Anlass für die Konfigurationsprüfung */
class NetworkObserved
{
    use Dispatchable;

    public function __construct(public string $customerId, public string $source) {}
}
