<?php

namespace Modules\Snmp\Console;

use Illuminate\Console\Command;
use Modules\Customers\Models\Customer;
use Modules\Snmp\Models\SnmpTarget;
use Modules\Snmp\Services\SnmpException;
use Modules\Snmp\Services\SnmpJobs;

class SnmpPollCommand extends Command
{
    protected $signature = 'snmp:poll {--customer= : Kundennummer oder ID} {--device= : Geräte-ID} {--due : nur fällige Geräte (Planer)}';

    protected $description = 'SNMP-Abfragen als Sensor-Jobs einreihen (ein offener Job je Gerät)';

    public function handle(SnmpJobs $jobs): int
    {
        $query = SnmpTarget::query()->with(['device', 'lastJob', 'sensor'])->where('enabled', true)
            ->whereHas('customer', fn ($q) => $q->whereNull('archived_at'));
        if ($c = $this->option('customer')) {
            $customer = Customer::query()->where('customer_number', $c)->orWhere('id', $c)->first();
            if (! $customer) {
                $this->error("Kunde „{$c}“ nicht gefunden.");

                return self::FAILURE;
            }
            $query->where('customer_id', $customer->id);
        }
        if ($d = $this->option('device')) {
            $query->where('device_id', $d);
        }

        $queued = 0;
        foreach ($query->get() as $target) {
            if (($this->option('due') && ! $target->isDue()) || $target->lastJob?->isOpen()) {
                continue;
            }
            try {
                $jobs->queue($target);
                $queued++;
            } catch (SnmpException $e) {
                $target->forceFill(['last_poll_at' => now(), 'last_status' => 'failed', 'last_error' => $e->getMessage()])->save();
                $this->warn("{$target->device->name}: {$e->getMessage()}");
            }
        }
        $this->info("{$queued} SNMP-Abfrage(n) eingereiht.");

        return self::SUCCESS;
    }
}
