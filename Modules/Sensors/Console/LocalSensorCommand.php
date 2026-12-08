<?php

namespace Modules\Sensors\Console;

use Illuminate\Console\Command;
use Modules\Sensors\Models\Sensor;

/** Lokalen Sensor des Masters anlegen bzw. neu einschreiben und das Enrollment-Token ausgeben */
class LocalSensorCommand extends Command
{
    protected $signature = 'sensor:local {--name=Lokaler Sensor : Anzeigename}';

    protected $description = 'Enrollment-Token für den lokalen Sensor (Docker-Dienst „sensor“) ausgeben';

    public function handle(): int
    {
        $sensor = Sensor::query()->whereNull('customer_id')->oldest()->first()
            ?? Sensor::create(['customer_id' => null, 'name' => (string) $this->option('name')]);
        $token = $sensor->issueEnrollmentToken();

        $this->line("Sensor: {$sensor->name} ({$sensor->id})");
        $this->line('Enrollment-Token (24 h gültig, nur einmal nutzbar):');
        $this->line($token);

        return self::SUCCESS;
    }
}
