<?php

namespace Modules\Unifi\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Customers\Models\Customer;
use Modules\Unifi\Models\UnifiConsole;
use Modules\Unifi\Services\UnifiClient;
use Modules\Unifi\Services\UnifiConnectionException;
use Modules\UserManagement\Support\Permissions;

/** UniFi-Konsolen eines Kunden (Zugangsdaten verschlüsselt, Schlüssel wird nie ausgegeben) */
class UnifiConsoleController extends Controller
{
    public function index(Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);

        return response()->json(['data' => $customer->hasMany(UnifiConsole::class)->orderBy('name')->get()->map(fn ($c) => $this->json($c))]);
    }

    public function store(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $this->authorize(Permissions::INTEGRATIONS_MANAGE);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'mode' => ['required', Rule::in([UnifiConsole::MODE_LOCAL, UnifiConsole::MODE_CLOUD])],
            'base_url' => ['required_if:mode,local', 'nullable', 'url:https,http', 'max:255'],
            'console_id' => ['required_if:mode,cloud', 'nullable', 'string', 'max:255'],
            'network_path' => ['nullable', 'string', 'max:100'],
            'api_key' => ['required', 'string', 'max:500'],
            'verify_tls' => ['boolean'],
            'site_id' => ['nullable', Rule::exists('sites', 'id')->where('customer_id', $customer->id)],
        ]);

        $console = $customer->hasMany(UnifiConsole::class)->create($data);

        return response()->json(['data' => $this->json($console)], 201);
    }

    public function destroy(UnifiConsole $console): JsonResponse
    {
        $this->authorize('view', $console->customer);
        $this->authorize(Permissions::INTEGRATIONS_MANAGE);
        $console->delete();

        return response()->json(null, 204);
    }

    /** Verbindungstest: Version und Anzahl Sites der offiziellen API */
    public function test(UnifiConsole $console): JsonResponse
    {
        $this->authorize('view', $console->customer);
        $this->authorize(Permissions::INTEGRATIONS_MANAGE);

        try {
            $client = UnifiClient::forConsole($console);
            $info = $client->integration('v1/info');
            $sites = $info->successful() ? $client->integration('v1/sites', ['limit' => 1]) : null;
        } catch (UnifiConnectionException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()]);
        }

        return response()->json(array_filter([
            'ok' => $info->successful() && $sites?->successful(),
            'application_version' => $info->json('applicationVersion'),
            'sites' => $sites?->json('totalCount') ?? (is_array($sites?->json('data')) ? count($sites->json('data')) : null),
            'error' => $info->failed() ? UnifiClient::errorOf($info) : ($sites?->failed() ? UnifiClient::errorOf($sites) : null),
        ], fn ($v) => $v !== null));
    }

    private function json(UnifiConsole $c): array
    {
        return [
            'id' => $c->id,
            'customer_id' => $c->customer_id,
            'site_id' => $c->site_id,
            'name' => $c->name,
            'mode' => $c->mode,
            'base_url' => $c->base_url,
            'console_id' => $c->console_id,
            'network_path' => $c->network_path,
            'verify_tls' => $c->verify_tls,
            'last_probe_at' => $c->last_probe_at?->toIso8601String(),
            'last_probe_summary' => $c->last_probe_summary,
        ];
    }
}
