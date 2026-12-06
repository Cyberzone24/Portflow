<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Network\Models\Device;
use Modules\Network\Models\LifecycleEvent;

/** Lebenszyklus eines Geräts (#56) */
class LifecycleController extends Controller
{
    public function store(Request $request, Device $device): JsonResponse
    {
        $this->authorize('update', $device);
        $data = $request->validate([
            'event' => ['required', Rule::in(array_keys(LifecycleEvent::EVENTS))],
            'date' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $event = $device->lifecycleEvents()->create($data);

        return response()->json(['data' => ['id' => $event->id, 'event' => $event->event, 'date' => $event->date->toDateString(), 'note' => $event->note]], 201);
    }

    public function destroy(Device $device, LifecycleEvent $event): JsonResponse
    {
        $this->authorize('update', $device);
        abort_unless($event->device_id === $device->id, 404);
        $event->delete();

        return response()->json(null, 204);
    }
}
