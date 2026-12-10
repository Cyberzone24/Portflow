<?php

namespace Modules\Cybertools\Services;

use App\Support\Mac;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Customers\Models\Customer;
use Modules\Customers\Services\CustomerDirectory;
use Modules\Cybertools\Models\CybertoolsContract;
use Modules\Cybertools\Models\CybertoolsDevice;
use Modules\Cybertools\Models\SyncState;

/**
 * Delta-Abgleich mit Cybertools (führend für Kunden, Verträge, Inventar).
 *
 * Je Ressource: erster Lauf ohne updated_since, danach updated_since = meta.server_time des letzten
 * erfolgreichen Laufs (Uhr von Cybertools, kein Zeitversatz) plus include_deleted=1. Der Zeitpunkt wird
 * erst nach dem vollständigen Durchlauf aller Seiten gespeichert; Teilläufe werden beim nächsten Mal
 * wiederholt (alle Schritte sind idempotent).
 */
class CybertoolsSync
{
    public const RESOURCES = ['customers', 'contracts', 'devices'];

    /** @var array<int, string|null> Cybertools-Kunden-ID → Portflow-UUID (Cache je Lauf) */
    protected array $customerIds = [];

    public function __construct(
        protected CybertoolsClient $client,
        protected CustomerDirectory $directory,
    ) {}

    /**
     * @return array<string, array{ok: bool, stats?: array, error?: string}>
     */
    public function run(bool $full = false): array
    {
        $result = [];
        foreach (self::RESOURCES as $resource) {
            $result[$resource] = $this->syncResource($resource, $full);
        }
        // Verträge/Geräte, die vor ihrem Kunden ankamen, nachträglich zuordnen; Merkmale täglich neu,
        // weil Verträge mit dem Datum aus- oder einlaufen, ohne dass Cybertools sie ändert
        $this->linkMirrors();
        $this->refreshFeatures();
        $result['documentation_links'] = $this->pushDocumentationLinks();

        return $result;
    }

    public function syncResource(string $resource, bool $full = false): array
    {
        $state = SyncState::for("cybertools.{$resource}");
        $state->fill(['last_started_at' => now()])->save();
        $stats = ['received' => 0, 'created' => 0, 'updated' => 0, 'archived' => 0, 'skipped' => 0, 'errors' => 0];
        $touchedCustomers = [];

        $query = ['include_deleted' => 1];
        if (! $full && $state->cursor) {
            $query['updated_since'] = $state->cursor;
        }

        try {
            $meta = $this->client->each($resource, $query, function (array $item) use ($resource, &$stats, &$touchedCustomers) {
                $stats['received']++;
                try {
                    // Savepoint je Eintrag: ein fehlerhafter Datensatz bricht den Lauf nicht ab
                    $outcome = DB::transaction(fn () => match ($resource) {
                        'customers' => $this->upsertCustomer($item),
                        'contracts' => $this->upsertContract($item, $touchedCustomers),
                        'devices' => $this->upsertDevice($item),
                    });
                    $stats[$outcome]++;
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    Log::warning("Cybertools-Abgleich ({$resource}) Eintrag {$this->idOf($item)} fehlgeschlagen.", ['error' => $e->getMessage()]);
                }
            });

            if ($resource === 'contracts' && $touchedCustomers) {
                $this->refreshFeatures(array_keys($touchedCustomers));
            }

            $state->fill([
                // Bei Fehlern in Einzelnen Einträgen den Zeitpunkt nicht weiterschieben → nächster Lauf versucht es erneut
                'cursor' => $stats['errors'] === 0 ? ($meta['server_time'] ?? $state->cursor) : $state->cursor,
                'last_finished_at' => now(),
                'last_success_at' => $stats['errors'] === 0 ? now() : $state->last_success_at,
                'last_error' => $stats['errors'] ? __(':errors Einträge konnten nicht übernommen werden (siehe Log).', ['errors' => $stats['errors']]) : null,
                'stats' => $stats,
            ])->save();

            return ['ok' => $stats['errors'] === 0, 'stats' => $stats];
        } catch (CybertoolsException $e) {
            $state->fill(['last_finished_at' => now(), 'last_error' => $e->getMessage(), 'stats' => $stats])->save();
            Log::error("Cybertools-Abgleich ({$resource}) abgebrochen: {$e->getMessage()}");

            return ['ok' => false, 'stats' => $stats, 'error' => $e->getMessage()];
        }
    }

    /** @return 'created'|'updated'|'archived'|'skipped' */
    protected function upsertCustomer(array $item): string
    {
        $address = $item['address'] ?? null;
        // Nur Kunden, keine Lieferanten oder Mitarbeiter (Cybertools führt alle Geschäftspartner)
        if (! in_array($item['role'] ?? null, config('cybertools.import_roles', ['customer', null]), true)) {
            return 'skipped';
        }

        $customer = Customer::query()->where('cybertools_id', $item['id'])->first()
            // Gleiche Kundennummer bei einem lokal angelegten Kunden → übernehmen statt doppelt anlegen
            ?? (filled($item['customer_number'] ?? null)
                ? Customer::query()->whereNull('cybertools_id')->where('customer_number', $item['customer_number'])->first()
                : null);

        $deleted = filled($item['deleted_at'] ?? null);
        if (! $customer && $deleted) {
            return 'skipped'; // gelöscht und nie übernommen
        }
        $customer ??= new Customer;
        $isNew = ! $customer->exists;

        $customer->fill([
            'customer_number' => $item['customer_number'] ?? null,
            'name' => $item['name'],
            'is_active' => (bool) ($item['active'] ?? true),
            'email' => $item['email'] ?? null,
            'phone' => $item['phone'] ?? null,
            'website' => $item['website'] ?? null,
            'street' => $address['street'] ?? null,
            'address_addition' => $address['addition'] ?? null,
            'zip_code' => $address['zip_code'] ?? null,
            'city' => $address['city'] ?? null,
            'country' => isset($address['country']) ? strtoupper(substr((string) $address['country'], 0, 2)) : null,
            'lat' => $address['lat'] ?? null,
            'lng' => $address['lng'] ?? null,
            'source' => Customer::SOURCE_CYBERTOOLS,
            'cybertools_id' => $item['id'],
            'cybertools_url' => $item['url'] ?? null,
            'cybertools_synced_at' => now(),
            // In Cybertools gelöscht → archivieren (Doku bleibt), sonst aktiv in Portflow
            'archived_at' => $deleted ? ($customer->archived_at ?? now()) : null,
        ])->save();
        $this->customerIds[(int) $item['id']] = $customer->id;

        if (! $deleted) {
            $this->directory->ensurePrimarySite($customer);
        }

        return $deleted ? 'archived' : ($isNew ? 'created' : 'updated');
    }

    protected function upsertContract(array $item, array &$touchedCustomers): string
    {
        $customerId = $this->localCustomerId($item['customer']['id'] ?? null);
        $contract = CybertoolsContract::query()->find($item['id']);
        $previousCustomer = $contract?->customer_id;
        $isNew = $contract === null;
        $contract ??= new CybertoolsContract(['id' => $item['id']]);

        $contract->fill([
            'customer_id' => $customerId,
            'cybertools_customer_id' => $item['customer']['id'] ?? null,
            'contract_number' => $item['contract_number'] ?? null,
            'name' => $item['name'] ?? null,
            'kind' => $item['kind'] ?? null,
            'status' => (string) ($item['status'] ?? 'active'),
            'starts_on' => $item['starts_on'] ?? null,
            'ends_on' => $item['ends_on'] ?? null,
            'features' => array_values(array_unique(array_map('strval', $item['features'] ?? []))),
            'sla' => $item['sla'] ?? null,
            'remote_updated_at' => $this->date($item['updated_at'] ?? null),
            'deleted_at' => $this->date($item['deleted_at'] ?? null),
        ])->save();

        foreach (array_filter([$customerId, $previousCustomer]) as $id) {
            $touchedCustomers[$id] = true;
        }

        return $isNew ? 'created' : 'updated';
    }

    protected function upsertDevice(array $item): string
    {
        $device = CybertoolsDevice::query()->find($item['id']);
        $isNew = $device === null;
        $device ??= new CybertoolsDevice(['id' => $item['id']]);
        $macs = collect($item['mac_addresses'] ?? [])->map(fn ($m) => Mac::normalize($m))->filter()->unique()->values();

        $device->fill([
            'customer_id' => $this->localCustomerId($item['customer']['id'] ?? null),
            'cybertools_customer_id' => $item['customer']['id'] ?? null,
            'status' => $item['status'] ?? null,
            'category' => $item['category'] ?? null,
            'manufacturer' => $item['manufacturer'] ?? null,
            'model' => $item['model'] ?? null,
            'serial_number' => $item['serial_number'] ?? null,
            'asset_tag' => $item['asset_tag'] ?? null,
            'mac_addresses' => $macs->all(),
            'purchase_date' => $item['purchase_date'] ?? null,
            'deploy_date' => $item['deploy_date'] ?? null,
            'manufacturer_warranty_until' => $item['manufacturer_warranty_until'] ?? null,
            'warranty_until' => $item['warranty_until'] ?? null,
            'url' => $item['url'] ?? null,
            'remote_updated_at' => $this->date($item['updated_at'] ?? null),
            'deleted_at' => $this->date($item['deleted_at'] ?? null),
        ])->save();

        DB::table('cybertools_device_macs')->where('cybertools_device_id', $device->id)->delete();
        if ($device->deleted_at === null && $macs->isNotEmpty()) {
            DB::table('cybertools_device_macs')->insert($macs->map(fn ($mac) => ['cybertools_device_id' => $device->id, 'mac' => $mac])->all());
        }

        return $isNew ? 'created' : 'updated';
    }

    /** Spiegel-Datensätze ohne Portflow-Kunden zuordnen, sobald der Kunde übernommen ist */
    public function linkMirrors(): void
    {
        foreach ([CybertoolsContract::class, CybertoolsDevice::class] as $model) {
            $model::query()->whereNull('customer_id')->whereNotNull('cybertools_customer_id')
                ->get()
                ->each(function ($row) {
                    if ($id = $this->localCustomerId($row->cybertools_customer_id)) {
                        $row->forceFill(['customer_id' => $id])->save();
                    }
                });
        }
    }

    /** Leistungsmerkmale je Kunde = Vereinigung aller heute aktiven Verträge */
    public function refreshFeatures(?array $customerIds = null): void
    {
        $today = now();
        Customer::query()
            ->when($customerIds !== null, fn ($q) => $q->whereIn('id', $customerIds))
            ->where('source', Customer::SOURCE_CYBERTOOLS)
            ->each(function (Customer $customer) use ($today) {
                $features = CybertoolsContract::query()->where('customer_id', $customer->id)->get()
                    ->filter(fn (CybertoolsContract $c) => $c->isActiveOn($today))
                    ->flatMap(fn (CybertoolsContract $c) => $c->features ?? [])
                    ->unique()->sort()->values()->all();
                if ($features !== ($customer->features ?? [])) {
                    $customer->forceFill(['features' => $features])->save();
                }
            });
    }

    /** Doku-Link „Netzwerkdoku (Portflow)“ für alle übernommenen Kunden ohne Link setzen */
    public function pushDocumentationLinks(): array
    {
        if (! config('cybertools.push_documentation_links')) {
            return ['ok' => true, 'stats' => ['pushed' => 0, 'disabled' => true]];
        }
        $stats = ['pushed' => 0, 'errors' => 0];
        $error = null;
        $authProblem = false;

        Customer::query()
            ->where('source', Customer::SOURCE_CYBERTOOLS)
            ->whereNotNull('cybertools_id')
            ->whereNull('archived_at')
            ->whereNull('documentation_link_pushed_at')
            ->orderBy('name')
            ->get()
            ->each(function (Customer $customer) use (&$stats, &$error, &$authProblem) {
                if ($authProblem) {
                    return false; // Token ungültig oder ohne Recht: nicht für jeden Kunden erneut versuchen
                }
                try {
                    $this->client->putDocumentationLink(
                        $customer->cybertools_id,
                        self::linkKey($customer),
                        (string) config('cybertools.documentation_link_title'),
                        config('portflow.frontend_url').'/customers/'.$customer->id,
                    );
                    $customer->forceFill(['documentation_link_pushed_at' => now()])->save();
                    $stats['pushed']++;
                } catch (CybertoolsException $e) {
                    $stats['errors']++;
                    $error = $e->getMessage();
                    $authProblem = $e->isAuthProblem();
                }
            });

        return ['ok' => $stats['errors'] === 0, 'stats' => $stats] + ($error ? ['error' => $error] : []);
    }

    public static function linkKey(Customer $customer): string
    {
        return 'customer-'.$customer->id;
    }

    /** Cybertools-Kunden-ID → Portflow-UUID (null, wenn nicht übernommen, z. B. Lieferant) */
    protected function localCustomerId(?int $cybertoolsId): ?string
    {
        if ($cybertoolsId === null) {
            return null;
        }
        if (! array_key_exists($cybertoolsId, $this->customerIds)) {
            $this->customerIds[$cybertoolsId] = Customer::query()->where('cybertools_id', $cybertoolsId)->value('id');
        }

        return $this->customerIds[$cybertoolsId];
    }

    protected function date(?string $value): ?Carbon
    {
        return $value ? Carbon::parse($value)->utc() : null;
    }

    protected function idOf(array $item): string
    {
        return (string) Arr::get($item, 'id', '?');
    }
}
