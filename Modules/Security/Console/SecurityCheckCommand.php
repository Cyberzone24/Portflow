<?php

namespace Modules\Security\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Modules\Customers\Models\Customer;
use Modules\Security\Services\CheckRunner;
use Modules\Security\Services\CveLookup;

class SecurityCheckCommand extends Command
{
    protected $signature = 'security:check {customer? : Kunden-ID oder Kundennummer; ohne Angabe alle aktiven Kunden} {--no-cve : CVE-Daten nicht bei der NVD nachladen (nur Cache)}';

    protected $description = 'Konfigurationsprüfung (Regelwerk) ausführen und Befunde abgleichen';

    public function handle(CheckRunner $runner, CveLookup $cves): int
    {
        $arg = $this->argument('customer');
        $customers = Customer::query()->whereNull('archived_at')
            ->when($arg, fn ($q) => Str::isUuid($arg) ? $q->where('id', $arg) : $q->where('customer_number', $arg))
            ->get();
        if ($arg && $customers->isEmpty()) {
            $this->error("Kunde „{$arg}“ nicht gefunden.");

            return self::FAILURE;
        }

        $rows = [];
        foreach ($customers as $customer) {
            if (! $this->option('no-cve') && ($n = $cves->refreshCustomer($customer))) {
                $this->line("{$customer->name}: {$n} Softwareversion(en) bei der NVD abgefragt");
            }
            $s = $runner->run($customer, 'manual')->stats;
            $rows[] = [$customer->customer_number ?? '–', $customer->name, $s['findings'], $s['new'], $s['fixed'], $s['errors'] ? implode(', ', array_keys($s['errors'])) : ''];
        }
        $this->table(['Nr.', 'Kunde', 'Befunde', 'neu', 'behoben', 'Fehler'], $rows);

        return collect($rows)->contains(fn ($r) => $r[5] !== '') ? self::FAILURE : self::SUCCESS;
    }
}
