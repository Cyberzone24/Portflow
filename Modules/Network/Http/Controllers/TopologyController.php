<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Customers\Models\Customer;
use Modules\Network\Services\Topology;

/** Topologie als Raster (#54): Knoten, Kanten mit Soll/Ist-Status und ein festes Layout */
class TopologyController extends Controller
{
    public function show(Request $request, Customer $customer, Topology $topology): JsonResponse
    {
        $this->authorize('view', $customer);
        $data = $request->validate([
            'site_id' => ['nullable', 'uuid', Rule::exists('sites', 'id')->where('customer_id', $customer->id)],
            'endpoints' => ['sometimes', 'boolean'],
            'unknown' => ['sometimes', 'boolean'],
        ]);

        return response()->json([
            'data' => $topology->build($customer->id, $data['site_id'] ?? null, $request->boolean('endpoints'), $request->boolean('unknown')),
            'sites' => $customer->sites()->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
