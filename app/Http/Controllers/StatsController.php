<?php

namespace App\Http\Controllers;

use App\Services\CustomerStats;
use App\Support\Labels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Customers\Models\Customer;

/** Statistik-Dashboard je Kunde (#20) */
class StatsController extends Controller
{
    /**
     * Aktuelle Kennzahlen und Verlauf. Der Verlauf kommt aus den nächtlichen Schnappschüssen (portflow:stats);
     * der heutige Tag zeigt immer den aktuellen Stand.
     */
    public function show(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $data = $request->validate(['days' => ['nullable', 'integer', 'min:7', 'max:730']]);
        $service = new CustomerStats($customer);
        $stats = $service->compute();
        $today = now()->toDateString();
        $history = array_values(array_filter($service->history((int) ($data['days'] ?? 90)), fn ($h) => $h['day'] !== $today));
        $history[] = ['day' => $today, 'metrics' => $stats['series']];

        return response()->json([
            'data' => $stats,
            'history' => $history,
            'series' => Labels::tr(CustomerStats::SERIES),
        ]);
    }
}
