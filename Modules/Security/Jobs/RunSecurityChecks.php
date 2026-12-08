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

class RunSecurityChecks implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 300;

    public int $tries = 1;

    public int $uniqueFor = 300;

    public function __construct(public Customer $customer, public string $trigger = 'schedule') {}

    public function uniqueId(): string
    {
        return $this->customer->id;
    }

    public function handle(CheckRunner $runner): void
    {
        $runner->run($this->customer, $this->trigger);
    }
}
