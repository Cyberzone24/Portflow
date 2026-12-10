<?php

namespace Modules\Cybertools\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Customers\Models\Customer;
use Modules\Cybertools\Jobs\SyncCybertools;
use Modules\Cybertools\Models\SyncState;
use Modules\Cybertools\Services\CybertoolsSync;
use Modules\UserManagement\Support\Permissions;

class CybertoolsStatusController extends Controller
{
    public function show(): JsonResponse
    {
        $this->authorize(Permissions::INTEGRATIONS_MANAGE);

        return response()->json(['data' => [
            'enabled' => (bool) config('cybertools.enabled'),
            'url' => config('cybertools.url') ?: null,
            'customers' => Customer::query()->where('source', Customer::SOURCE_CYBERTOOLS)->whereNull('archived_at')->count(),
            'resources' => collect(CybertoolsSync::RESOURCES)->map(function ($resource) {
                $state = SyncState::query()->find("cybertools.{$resource}");

                return [
                    'resource' => $resource,
                    'cursor' => $state?->cursor,
                    'last_started_at' => $state?->last_started_at?->toIso8601String(),
                    'last_success_at' => $state?->last_success_at?->toIso8601String(),
                    'last_error' => $state?->last_error,
                    'stats' => $state?->stats,
                ];
            })->values(),
        ]]);
    }

    public function sync(): JsonResponse
    {
        $this->authorize(Permissions::INTEGRATIONS_MANAGE);
        abort_unless(config('cybertools.enabled'), 422, __('Cybertools ist nicht eingerichtet.'));

        SyncCybertools::dispatch(request()->boolean('full'));
        activity('integrations')->causedBy(request()->user())->event('sync_requested')->log(__('Cybertools-Abgleich angestoßen'));

        return response()->json(['message' => __('Abgleich gestartet.')], 202);
    }
}
