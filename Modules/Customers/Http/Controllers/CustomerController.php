<?php

namespace Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Customers\Http\Resources\CustomerResource;
use Modules\Customers\Models\Customer;
use Modules\Customers\Services\CustomerDirectory;

class CustomerController extends Controller
{
    public function __construct(protected CustomerDirectory $directory) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'include_archived' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $customers = Customer::query()
            ->visibleTo($request->user())
            ->search($data['search'] ?? null)
            ->when(! ($data['include_archived'] ?? false), fn ($q) => $q->whereNull('archived_at'))
            ->withCount('sites')
            ->orderBy('name')
            ->paginate($data['per_page'] ?? 50)
            ->withQueryString();

        return CustomerResource::collection($customers);
    }

    public function show(Request $request, Customer $customer): CustomerResource
    {
        $this->authorize('view', $customer);

        return new CustomerResource($customer->load('sites')->loadCount('sites'));
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Customer::class);
        $data = $request->validate($this->rules() + [
            'customer_number' => ['nullable', 'string', 'max:50', 'unique:customers,customer_number'],
        ]);

        $customer = Customer::create($data + ['source' => Customer::SOURCE_LOCAL]);
        $this->directory->ensurePrimarySite($customer);

        return (new CustomerResource($customer->load('sites')))->response()->setStatusCode(201);
    }

    public function update(Request $request, Customer $customer): CustomerResource
    {
        $this->authorize('update', $customer);

        // Stammdaten und Archivierung von Cybertools-Kunden pflegt Cybertools
        abort_if($customer->isFromCybertools(), 422, __('Dieser Kunde wird in Cybertools gepflegt.'));

        $data = $request->validate(array_map(fn ($r) => array_merge(['sometimes'], $r), $this->rules()) + [
            'customer_number' => ['sometimes', 'nullable', 'string', 'max:50', 'unique:customers,customer_number,'.$customer->id.',id'],
            'archived' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('archived', $data)) {
            $customer->archived_at = $data['archived'] ? ($customer->archived_at ?? now()) : null;
            unset($data['archived']);
        }
        $customer->fill($data)->save();
        $this->directory->ensurePrimarySite($customer);

        return new CustomerResource($customer->load('sites'));
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'is_active' => ['boolean'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'url', 'max:255'],
            'street' => ['nullable', 'string', 'max:255'],
            'address_addition' => ['nullable', 'string', 'max:255'],
            'zip_code' => ['nullable', 'string', 'max:20'],
            'city' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'size:2'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ];
    }
}
