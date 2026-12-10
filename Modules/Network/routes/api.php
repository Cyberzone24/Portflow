<?php

use Illuminate\Support\Facades\Route;
use Modules\Network\Http\Controllers\AddressingController;
use Modules\Network\Http\Controllers\AttachmentController;
use Modules\Network\Http\Controllers\ConnectionController;
use Modules\Network\Http\Controllers\CustomFieldController;
use Modules\Network\Http\Controllers\DeviceController;
use Modules\Network\Http\Controllers\DeviceTemplateController;
use Modules\Network\Http\Controllers\ExchangeController;
use Modules\Network\Http\Controllers\LifecycleController;
use Modules\Network\Http\Controllers\LocationController;
use Modules\Network\Http\Controllers\PortController;
use Modules\Network\Http\Controllers\ReportController;
use Modules\Network\Http\Controllers\SearchController;
use Modules\Network\Http\Controllers\TopologyController;
use Modules\Network\Http\Controllers\WorkflowController;

Route::middleware(['auth:sanctum', 'active', 'token.ability'])->prefix('v1')->group(function () {
    Route::get('network/meta', [WorkflowController::class, 'meta']);
    Route::get('search', SearchController::class);

    // Gerätevorlagen (für alle Kunden)
    Route::get('device-templates', [DeviceTemplateController::class, 'index']);
    Route::post('device-templates', [DeviceTemplateController::class, 'store']);
    Route::patch('device-templates/{template}', [DeviceTemplateController::class, 'update']);
    Route::delete('device-templates/{template}', [DeviceTemplateController::class, 'destroy']);
    Route::post('devices/{device}/template', [DeviceTemplateController::class, 'fromDevice']);

    // Import und Export
    Route::get('network/exchange-schema', [ExchangeController::class, 'schema']);
    Route::get('customers/{customer}/export', [ExchangeController::class, 'export']);
    Route::post('customers/{customer}/import', [ExchangeController::class, 'import']);

    // Orte
    Route::get('customers/{customer}/locations', [LocationController::class, 'index']);
    Route::post('customers/{customer}/locations', [LocationController::class, 'store']);
    Route::get('locations/{location}', [LocationController::class, 'show']);
    Route::get('locations/{location}/rack', [LocationController::class, 'rack']);
    Route::get('locations/{location}/scene', [LocationController::class, 'scene']);
    Route::patch('locations/{location}', [LocationController::class, 'update']);
    Route::delete('locations/{location}', [LocationController::class, 'destroy']);

    // Geräte und Ports
    Route::get('customers/{customer}/devices', [DeviceController::class, 'index']);
    Route::post('customers/{customer}/devices', [DeviceController::class, 'store']);
    Route::get('devices/{device}', [DeviceController::class, 'show']);
    Route::patch('devices/{device}', [DeviceController::class, 'update']);
    Route::delete('devices/{device}', [DeviceController::class, 'destroy']);
    Route::post('devices/{device}/ports', [PortController::class, 'store']);
    Route::post('devices/{device}/lifecycle', [LifecycleController::class, 'store']);
    Route::delete('devices/{device}/lifecycle/{event}', [LifecycleController::class, 'destroy']);
    Route::get('ports/{port}', [PortController::class, 'show']);
    Route::patch('ports/{port}', [PortController::class, 'update']);
    Route::delete('ports/{port}', [PortController::class, 'destroy']);
    Route::get('ports/{port}/trace', [PortController::class, 'trace']);
    Route::get('ports/{port}/suggestions', [PortController::class, 'suggestions']);
    Route::post('ports/{port}/drift/accept', [WorkflowController::class, 'acceptDrift']);

    // Anhänge (Fotos, Dokumente)
    Route::get('devices/{device}/attachments', [AttachmentController::class, 'forDevice']);
    Route::post('devices/{device}/attachments', [AttachmentController::class, 'storeForDevice']);
    Route::get('locations/{location}/attachments', [AttachmentController::class, 'forLocation']);
    Route::post('locations/{location}/attachments', [AttachmentController::class, 'storeForLocation']);
    Route::get('attachments/{attachment}/file', [AttachmentController::class, 'file']);
    Route::patch('attachments/{attachment}', [AttachmentController::class, 'update']);
    Route::delete('attachments/{attachment}', [AttachmentController::class, 'destroy']);

    // Verbindungen
    Route::get('customers/{customer}/connections', [ConnectionController::class, 'index']);
    Route::post('customers/{customer}/connections', [ConnectionController::class, 'store']);
    Route::get('connections/{connection}', [ConnectionController::class, 'show']);
    Route::patch('connections/{connection}', [ConnectionController::class, 'update']);
    Route::delete('connections/{connection}', [ConnectionController::class, 'destroy']);

    // VLANs und IP-Bereiche
    Route::get('customers/{customer}/vlans', [AddressingController::class, 'vlans']);
    Route::post('customers/{customer}/vlans', [AddressingController::class, 'storeVlan']);
    Route::patch('vlans/{vlan}', [AddressingController::class, 'updateVlan']);
    Route::delete('vlans/{vlan}', [AddressingController::class, 'destroyVlan']);
    Route::get('customers/{customer}/ip-ranges', [AddressingController::class, 'ipRanges']);
    Route::post('customers/{customer}/ip-ranges', [AddressingController::class, 'storeIpRange']);
    Route::patch('ip-ranges/{range}', [AddressingController::class, 'updateIpRange']);
    Route::delete('ip-ranges/{range}', [AddressingController::class, 'destroyIpRange']);
    Route::get('customers/{customer}/wlans', [AddressingController::class, 'wlans']);
    Route::post('customers/{customer}/wlans', [AddressingController::class, 'storeWlan']);
    Route::patch('wlans/{wlan}', [AddressingController::class, 'updateWlan']);
    Route::delete('wlans/{wlan}', [AddressingController::class, 'destroyWlan']);

    // Workflows
    Route::post('customers/{customer}/links', [WorkflowController::class, 'recordLink']);
    Route::get('customers/{customer}/portview', [WorkflowController::class, 'portview']);
    Route::get('customers/{customer}/drift', [WorkflowController::class, 'drift']);
    Route::get('customers/{customer}/journal', [WorkflowController::class, 'journal']);
    // Berichte
    Route::get('customers/{customer}/reports/stale-ports', [ReportController::class, 'stalePorts']);
    Route::get('customers/{customer}/reports/clients', [ReportController::class, 'clients']);
    Route::get('customers/{customer}/reports/topology', [ReportController::class, 'topology']);
    Route::get('customers/{customer}/topology', [TopologyController::class, 'show']);

    // Eigene Felder (#59)
    Route::get('custom-fields', [CustomFieldController::class, 'index']);
    Route::post('custom-fields', [CustomFieldController::class, 'store']);
    Route::patch('custom-fields/{field}', [CustomFieldController::class, 'update']);
    Route::delete('custom-fields/{field}', [CustomFieldController::class, 'destroy']);
});
