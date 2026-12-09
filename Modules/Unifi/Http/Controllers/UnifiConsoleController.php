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
use Modules\Unifi\Services\UnifiSync;
use Modules\Unifi\Services\UnifiSyncException;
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

        $data = $request->validate($this->rules($request, $customer));
        $console = $customer->hasMany(UnifiConsole::class)->create($data);

        return response()->json(['data' => $this->json($console)], 201);
    }

    /** Ändern; ein leerer bzw. fehlender api_key behält den gespeicherten Schlüssel */
    public function update(Request $request, UnifiConsole $console): JsonResponse
    {
        $this->authorize('view', $console->customer);
        $this->authorize(Permissions::INTEGRATIONS_MANAGE);

        $data = $request->validate($this->rules($request, $console->customer, $console));
        if (empty($data['api_key'])) {
            unset($data['api_key']);
        }
        $console->update($data);

        return response()->json(['data' => $this->json($console)]);
    }

    /** Jetzt abgleichen (synchron, damit das Ergebnis direkt sichtbar ist) */
    public function sync(UnifiConsole $console, UnifiSync $sync): JsonResponse
    {
        $this->authorize('editNetwork', $console->customer);

        try {
            $stats = $sync->run($console);
        } catch (UnifiConnectionException|UnifiSyncException $e) {
            return response()->json(['message' => $e->getMessage(), 'data' => $this->json($console->refresh())], 502);
        }

        return response()->json(['data' => $this->json($console->refresh()), 'stats' => $stats]);
    }

    private function rules(Request $request, Customer $customer, ?UnifiConsole $current = null): array
    {
        $req = $current ? 'sometimes' : 'required';
        $mode = $request->input('mode', $current?->mode);

        return [
            'name' => [$req, 'string', 'max:100'],
            'mode' => [$req, Rule::in([UnifiConsole::MODE_LOCAL, UnifiConsole::MODE_CLOUD])],
            'base_url' => [Rule::requiredIf($mode === UnifiConsole::MODE_LOCAL && ! $current?->base_url), 'nullable', 'url:https,http', 'max:255'],
            'console_id' => [Rule::requiredIf($mode === UnifiConsole::MODE_CLOUD && ! $current?->console_id), 'nullable', 'string', 'max:255'],
            'network_path' => ['nullable', 'string', 'max:100'],
            'unifi_site' => ['nullable', 'string', 'max:100'],
            'api_key' => [$current ? 'nullable' : 'required', 'string', 'max:500'],
            'verify_tls' => ['boolean'],
            'sync_enabled' => ['boolean'],
            'site_id' => ['nullable', Rule::exists('sites', 'id')->where('customer_id', $customer->id)],
        ];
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
            'unifi_site' => $c->unifi_site,
            'verify_tls' => $c->verify_tls,
            'sync_enabled' => $c->sync_enabled,
            'last_sync_at' => $c->last_sync_at?->toIso8601String(),
            'last_sync_status' => $c->last_sync_status,
            'last_sync_error' => $c->last_sync_error,
            'last_sync_stats' => $c->last_sync_stats,
            'last_probe_at' => $c->last_probe_at?->toIso8601String(),
            'last_probe_summary' => $c->last_probe_summary,
        ];
    }
}
