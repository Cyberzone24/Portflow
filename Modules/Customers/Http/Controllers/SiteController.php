<?php

namespace Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Customers\Http\Resources\SiteResource;
use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;
use Modules\Customers\Services\CustomerDirectory;

class SiteController extends Controller
{
    public function __construct(protected CustomerDirectory $directory) {}

    public function index(Customer $customer): AnonymousResourceCollection
    {
        $this->authorize('view', $customer);

        return SiteResource::collection($customer->sites()->get());
    }

    public function show(Site $site): SiteResource
    {
        $this->authorize('view', $site);

        return new SiteResource($site);
    }

    public function store(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('manageSites', $customer);
        $data = $request->validate($this->rules($customer));

        $site = DB::transaction(function () use ($customer, $data) {
            $first = ! $customer->sites()->exists();
            $site = $customer->sites()->create($data + ['source' => Site::SOURCE_MANUAL, 'is_primary' => false]);
            if ($first || ($data['is_primary'] ?? false)) {
                $this->directory->makePrimary($site);
            }

            return $site;
        });

        return (new SiteResource($site->fresh()))->response()->setStatusCode(201);
    }

    public function update(Request $request, Site $site): SiteResource
    {
        $this->authorize('update', $site);
        $data = $request->validate($this->rules($site->customer, $site));

        DB::transaction(function () use ($site, $data) {
            $site->fill(collect($data)->except('is_primary')->all());
            // Anschrift von Hand geändert → nicht mehr mit der Kundenanschrift abgleichen
            if ($site->source === Site::SOURCE_CUSTOMER_ADDRESS && $site->isDirty(Site::ADDRESS_FIELDS)) {
                $site->source = Site::SOURCE_MANUAL;
            }
            $site->save();
            if ($data['is_primary'] ?? false) {
                $this->directory->makePrimary($site);
            }
        });

        return new SiteResource($site->fresh());
    }

    public function destroy(Site $site): JsonResponse
    {
        $this->authorize('delete', $site);

        DB::transaction(function () use ($site) {
            $customerId = $site->customer_id;
            $wasPrimary = $site->is_primary;
            $site->delete();
            if ($wasPrimary && $next = Site::query()->where('customer_id', $customerId)->orderBy('name')->first()) {
                $this->directory->makePrimary($next);
            }
        });

        return response()->json(null, 204);
    }

    /** Beim Ändern (mit $site) sind alle Felder optional */
    private function rules(Customer $customer, ?Site $site = null): array
    {
        $req = $site ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'max:255', Rule::unique('sites', 'name')->where('customer_id', $customer->id)->ignore($site?->id)],
            'street' => ['nullable', 'string', 'max:255'],
            'address_addition' => ['nullable', 'string', 'max:255'],
            'zip_code' => ['nullable', 'string', 'max:20'],
            'city' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'size:2'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'is_primary' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'default_cable_type' => ['nullable', 'string', 'max:50'],
        ];
    }
}
