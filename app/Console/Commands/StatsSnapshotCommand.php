<?php

namespace App\Console\Commands;

use App\Services\CustomerStats;
use Illuminate\Console\Command;
use Modules\Customers\Models\Customer;
use Throwable;

/** Tageswerte je Kunde speichern (#20), Grundlage für den Verlauf im Statistik-Dashboard */
class StatsSnapshotCommand extends Command
{
    protected $signature = 'portflow:stats {--customer= : Nur diesen Kunden (ID)}';

    protected $description = 'Kennzahlen je Kunde für den Verlauf speichern';

    public function handle(): int
    {
        $failed = 0;
        Customer::query()->when($this->option('customer'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('name')->each(function (Customer $customer) use (&$failed) {
                try {
                    $series = (new CustomerStats($customer))->snapshot()['series'];
                    $this->line("{$customer->name}: {$series['devices']} Geräte, {$series['ports_active']}/{$series['ports_total']} Ports aktiv, {$series['findings_open']} offene Befunde");
                } catch (Throwable $e) {
                    report($e);
                    $this->error("{$customer->name}: {$e->getMessage()}");
                    $failed++;
                }
            });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
