<?php

namespace Modules\Sensors\Contracts;

use Modules\Sensors\Models\SensorJob;

/**
 * Job-Typ eines anderen Moduls (z. B. SNMP): eigene Parameter bei der Abholung und eigene Auswertung des Ergebnisses.
 * Registrierung im Provider des Moduls über SensorJobs::register().
 */
interface SensorJobHandler
{
    /** Anzeigename des Job-Typs */
    public function label(): string;

    /** Parameter, die der Sensor bei der Abholung bekommt; darf Zugangsdaten ergänzen (nur im Speicher des Sensors, nie in sensor_jobs) */
    public function paramsForSensor(SensorJob $job): array;

    /** Ergebnis bzw. Fehler übernehmen und den Job abschließen */
    public function finish(SensorJob $job, string $status, array $result, ?string $error): SensorJob;
}
