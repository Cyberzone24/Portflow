<?php

namespace Modules\Security\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Customers\Models\Customer;
use Modules\Security\Services\CheckRunner;
use Modules\Security\Services\CveLookup;

class RunSecurityChecks implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // CVE-Abfragen bei der NVD sind ratenbegrenzt (security.cve.budget_seconds)
    public int $timeout = 1200;

    public int $tries = 1;

    public int $uniqueFor = 1200;

    public function __construct(public Customer $customer, public string $trigger = 'schedule') {}

    public function uniqueId(): string
    {
        return $this->customer->id;
    }

    public function handle(CheckRunner $runner, CveLookup $cves): void
    {
        // Erst fehlende CVE-Daten holen (nur bei Softwareversionen aus Schwachstellen-Scans), dann prüfen
        $cves->refreshCustomer($this->customer);
        $runner->run($this->customer, $this->trigger);
    }
}
