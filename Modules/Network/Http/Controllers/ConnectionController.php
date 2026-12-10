<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Customers\Models\Customer;
use Modules\Network\Http\Resources\ConnectionResource;
use Modules\Network\Models\Connection;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Services\CustomFields;

/**
 * Verbindungen (Kabel). Ein Endgeräte- bzw. Switch-Port hat höchstens eine Ist-Verbindung,
 * ein durchreichender Port (Patchpanel, Dose, Kupplung) höchstens zwei.
 */
class ConnectionController extends Controller
{
    private const WITH = ['portA.device', 'portB.device', 'expectedPortA.device', 'expectedPortB.device'];

    public function index(Request $request, Customer $customer): AnonymousResourceCollection
    {
        $this->authorize('view', $customer);
        $data = $request->validate([
            'port_id' => ['nullable', 'uuid'],
            'device_id' => ['nullable', 'uuid'],
            'planned_only' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $portIds = ! empty($data['device_id']) ? DevicePort::query()->where('device_id', $data['device_id'])->pluck('id')->all()
            : (! empty($data['port_id']) ? [$data['port_id']] : null);

        return ConnectionResource::collection(Connection::query()->where('customer_id', $customer->id)
            ->when($portIds !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('port_a_id', $portIds)->orWhereIn('port_b_id', $portIds)
                ->orWhereIn('expected_port_a_id', $portIds)->orWhereIn('expected_port_b_id', $portIds)))
            ->when($data['planned_only'] ?? false, fn ($q) => $q->whereNull('port_a_id')->whereNull('port_b_id'))
            ->with(self::WITH)->latest()->paginate($data['per_page'] ?? 100)->withQueryString());
    }

    public function show(Connection $connection): ConnectionResource
    {
        $this->authorize('view', $connection);

        return new ConnectionResource($connection->load(self::WITH));
    }

    public function store(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('editNetwork', $customer);
        $data = $this->checked($request->validate($this->rules($customer)));
        if (array_key_exists('custom', $data)) {
            $data['custom'] = CustomFields::merge(null, $data['custom'], 'connection', $customer->id);
        }
        $replace = $request->boolean('replace');

        $connection = DB::transaction(function () use ($customer, $data, $replace) {
            $replaced = $this->makeRoom($data, $replace);
            $connection = Connection::create($data + ['customer_id' => $customer->id, 'source' => 'manual']);
            if ($replaced) {
                JournalEntry::record($connection, $customer->id, 'ui', 'connection_replaced', __('Verbindung ersetzt bestehende Kabel'), ['replaced' => $replaced]);
            }

            return $connection;
        });

        return (new ConnectionResource($connection->load(self::WITH)))->response()->setStatusCode(201);
    }

    public function update(Request $request, Connection $connection): ConnectionResource
    {
        $this->authorize('update', $connection);
        $data = $this->checked($request->validate($this->rules($connection->customer, $connection)), $connection);
        if (array_key_exists('custom', $data)) {
            $data['custom'] = CustomFields::merge($connection->custom, $data['custom'], 'connection', $connection->customer_id);
        }
        DB::transaction(function () use ($connection, $data, $request) {
            $this->makeRoom($data + $connection->only(['port_a_id', 'port_b_id']), $request->boolean('replace'), $connection);
            $connection->update($data);
        });

        return new ConnectionResource($connection->fresh(self::WITH));
    }

    public function destroy(Connection $connection): JsonResponse
    {
        $this->authorize('delete', $connection);
        $connection->delete();

        return response()->json(null, 204);
    }

    private function rules(Customer $customer, ?Connection $current = null): array
    {
        $port = ['nullable', 'uuid', function ($attr, $value, $fail) use ($customer) {
            if ($value && ! DevicePort::query()->whereKey($value)->whereHas('device', fn ($q) => $q->where('customer_id', $customer->id))->exists()) {
                $fail(__('Port gehört nicht zu diesem Kunden.'));
            }
        }];

        return [
            'port_a_id' => $port, 'port_b_id' => $port, 'expected_port_a_id' => $port, 'expected_port_b_id' => $port,
            'cable_name' => ['nullable', 'string', 'max:255'],
            'cable_type' => ['nullable', 'string', 'max:50'],
            'length_m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'crossover' => ['sometimes', 'boolean'],
            'speed' => ['nullable', 'integer', 'min:1'],
            'group' => ['nullable', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in(array_keys(config('network.statuses')))],
            'description' => ['nullable', 'string', 'max:5000'],
            'replace' => ['sometimes', 'boolean'],
            ...CustomFields::rules('connection', $customer->id, $current !== null),
        ];
    }

    /** Zwei Enden je Seite, kein Port mit sich selbst */
    private function checked(array $data, ?Connection $current = null): array
    {
        unset($data['replace']);

        $merged = $data + ($current?->only(['port_a_id', 'port_b_id', 'expected_port_a_id', 'expected_port_b_id']) ?? []);
        $actual = array_filter([$merged['port_a_id'] ?? null, $merged['port_b_id'] ?? null]);
        $expected = array_filter([$merged['expected_port_a_id'] ?? null, $merged['expected_port_b_id'] ?? null]);
        if (count($actual) === 1 || count($expected) === 1 || (! $actual && ! $expected)) {
            throw ValidationException::withMessages(['port_a_id' => __('Eine Verbindung braucht zwei Enden (Ist und/oder Soll).')]);
        }
        if ((count($actual) === 2 && count(array_unique($actual)) === 1) || (count($expected) === 2 && count(array_unique($expected)) === 1)) {
            throw ValidationException::withMessages(['port_b_id' => __('Ein Port kann nicht mit sich selbst verbunden werden.')]);
        }

        return $data;
    }

    /**
     * Platz an den Ist-Enden schaffen. Ohne replace → 409 mit den Konflikten.
     * Bei Durchreichen wird nur das Bein derselben Seite ersetzt (Infrastruktur vs. Dose/Endgerät).
     */
    private function makeRoom(array $data, bool $replace, ?Connection $self = null): array
    {
        $ends = array_filter([$data['port_a_id'] ?? null, $data['port_b_id'] ?? null]);
        if (count($ends) !== 2) {
            return [];
        }
        $ports = DevicePort::with('device')->findMany($ends)->keyBy('id');
        $conflicts = collect();
        foreach ($ends as $i => $id) {
            $port = $ports[$id];
            $newOther = $ports[$ends[1 - $i]];
            $existing = Connection::query()->where(fn ($q) => $q->where('port_a_id', $id)->orWhere('port_b_id', $id))
                ->when($self, fn ($q) => $q->whereKeyNot($self->id))->get();
            if ($existing->contains(fn (Connection $c) => $c->otherEnd($id, false) === $newOther->id)) {
                throw ValidationException::withMessages(['port_b_id' => __('Diese Verbindung gibt es schon.')]);
            }
            if (! $port->isPassthrough()) {
                $conflicts = $conflicts->merge($existing);
            } elseif ($existing->isNotEmpty()) {
                $sameSide = $existing->filter(function (Connection $c) use ($id, $newOther) {
                    $other = DevicePort::with('device')->find($c->otherEnd($id, false));

                    return $other && $other->isPassthrough() === $newOther->isPassthrough()
                        && $other->device->isInfrastructure() === $newOther->device->isInfrastructure();
                });
                $conflicts = $conflicts->merge($existing->count() >= 2 && $sameSide->isEmpty() ? $existing : $sameSide);
            }
        }
        $conflicts = $conflicts->unique('id');
        if ($conflicts->isEmpty()) {
            return [];
        }
        if (! $replace) {
            abort(response()->json([
                'message' => __('Am Port besteht schon eine Verbindung. Mit replace=true ersetzen.'),
                'conflicts' => ConnectionResource::collection($conflicts->each->load(self::WITH))->resolve(),
            ], 409));
        }
        $conflicts->each->delete();

        return $conflicts->pluck('id')->all();
    }
}
