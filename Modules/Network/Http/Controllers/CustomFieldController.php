<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Labels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Connection;
use Modules\Network\Models\CustomField;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\Location;
use Modules\UserManagement\Support\Permissions;

/**
 * Eigene Felder (#59): Definitionen je Objektart. Global pflegt, wer network.write hat;
 * Felder eines Kunden, wer dessen Netzwerkdoku bearbeiten darf.
 */
class CustomFieldController extends Controller
{
    /** Ohne customer_id nur globale Felder, mit customer_id globale und die des Kunden */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['nullable', 'uuid'],
            'entity' => ['nullable', Rule::in(array_keys(CustomField::ENTITIES))],
        ]);
        $customer = isset($data['customer_id']) ? Customer::findOrFail($data['customer_id']) : null;
        if ($customer) {
            $this->authorize('view', $customer);
        }
        $fields = CustomField::query()
            ->where(fn ($q) => $q->whereNull('customer_id')->when($customer, fn ($q) => $q->orWhere('customer_id', $customer->id)))
            ->when($data['entity'] ?? null, fn ($q, $e) => $q->where('entity', $e))
            ->orderBy('entity')->orderBy('sort')->orderBy('label')->get();

        return response()->json([
            'data' => $fields->map->toApi()->values(),
            'entities' => Labels::tr(CustomField::ENTITIES),
            'types' => Labels::tr(CustomField::TYPES),
            'can' => [
                'manage_global' => $request->user()->can(Permissions::NETWORK_WRITE),
                'manage_customer' => $customer ? $request->user()->can('editNetwork', $customer) : false,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $customer = $request->filled('customer_id') ? Customer::find($request->input('customer_id')) : null;
        $this->authorizeScope($customer);
        $data = $request->validate($this->rules($request, null));
        $this->checkKey($data['entity'], $data['key'], $customer?->id);
        $field = CustomField::create($data + ['customer_id' => $customer?->id]);

        return response()->json(['data' => $field->toApi()], 201);
    }

    /** Schlüssel, Objektart, Typ und Kunde bleiben fest; sonst müssten vorhandene Werte umgeschrieben werden */
    public function update(Request $request, CustomField $field): JsonResponse
    {
        $this->authorizeScope($field->customer);
        $data = $request->validate($this->rules($request, $field));
        if ($field->type === 'select' && array_key_exists('options', $data) && ! $data['options']) {
            throw ValidationException::withMessages(['options' => __('Eine Auswahl braucht mindestens einen Wert.')]);
        }
        $field->update($data);

        return response()->json(['data' => $field->toApi()]);
    }

    /** Löschen entfernt auch die gespeicherten Werte an den Objekten */
    public function destroy(CustomField $field): JsonResponse
    {
        $this->authorizeScope($field->customer);
        DB::transaction(function () use ($field) {
            $query = match ($field->entity) {
                'device' => Device::query(),
                'location' => Location::query(),
                'connection' => Connection::query(),
                'port' => DevicePort::query(),
            };
            $query->whereNotNull('custom')
                ->when($field->customer_id, fn ($q) => $field->entity === 'port'
                    ? $q->whereHas('device', fn ($d) => $d->where('customer_id', $field->customer_id))
                    : $q->where('customer_id', $field->customer_id))
                ->chunkById(500, function ($models) use ($field) {
                    foreach ($models as $model) {
                        $custom = $model->custom ?? [];
                        if (array_key_exists($field->key, $custom)) {
                            unset($custom[$field->key]);
                            $model->custom = $custom ?: null;
                            $model->saveQuietly();
                        }
                    }
                });
            $field->delete();
        });

        return response()->json(null, 204);
    }

    private function authorizeScope(?Customer $customer): void
    {
        $customer ? $this->authorize('editNetwork', $customer) : $this->authorize(Permissions::NETWORK_WRITE);
    }

    private function rules(Request $request, ?CustomField $current): array
    {
        $type = $current?->type ?? $request->input('type');
        $fixed = $current ? 'prohibited' : 'required';

        return [
            'customer_id' => [$current ? 'prohibited' : 'nullable', 'uuid', Rule::exists('customers', 'id')],
            'entity' => [$fixed, Rule::in(array_keys(CustomField::ENTITIES))],
            'key' => [$fixed, 'string', 'regex:/^[a-z][a-z0-9_]{0,49}$/'],
            'type' => [$fixed, Rule::in(array_keys(CustomField::TYPES))],
            'label' => [$current ? 'sometimes' : 'required', 'string', 'max:100'],
            'options' => [$type === 'select' && ! $current ? 'required' : 'sometimes', 'nullable', 'array', 'max:100', $type === 'select' ? 'min:1' : 'max:0'],
            'options.*' => ['string', 'max:100', 'distinct'],
            'required' => ['sometimes', 'boolean'],
            'show_in_list' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'description' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** Ein Schlüssel je Objektart: kein Kundenfeld mit dem Schlüssel eines globalen Felds und umgekehrt */
    private function checkKey(string $entity, string $key, ?string $customerId): void
    {
        $clash = CustomField::query()->where('entity', $entity)->where('key', $key)
            ->when($customerId, fn ($q) => $q->where(fn ($q) => $q->whereNull('customer_id')->orWhere('customer_id', $customerId)))
            ->exists();
        if ($clash) {
            throw ValidationException::withMessages(['key' => __('Den Schlüssel „:key“ gibt es für diese Objektart schon.', ['key' => $key])]);
        }
    }
}
