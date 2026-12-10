<?php

namespace Modules\Automation\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Modules\Automation\Models\DeviceConfig;
use Modules\Automation\Services\AutomationException;
use Modules\Automation\Services\AutomationJobs;
use Modules\Automation\Services\ConfigBackups;
use Modules\Network\Models\Device;
use Modules\UserManagement\Support\Permissions;

/**
 * Konfigurationssicherung (#53). Konfigurationen enthalten Passwort-Hashes und Communities:
 * sehen dürfen sie nur Benutzer mit SSH-Rechten (Automation ausführen oder Integrationen verwalten).
 */
class ConfigBackupController extends Controller
{
    public function __construct(private ConfigBackups $backups) {}

    /** Versionen des Geräts (bei Stack-Mitgliedern die des Stack-Masters) */
    public function index(Request $request, Device $device): JsonResponse
    {
        $this->authorizeConfigs($request, $device);
        $target = AutomationJobs::targetFor($device)?->load('device:id,name', 'backupJob');
        $deviceId = $target?->device_id ?? $device->id;
        $job = $target?->backupJob;

        return response()->json([
            'data' => DeviceConfig::query()->where('device_id', $deviceId)->newest()->limit(500)->get()->map->toApi()->values(),
            'target' => $target ? [
                'device' => $target->device?->only(['id', 'name']), 'inherited' => $target->device_id !== $device->id,
                'backup' => $target->backup, 'backup_at' => $target->backup_at?->toIso8601String(),
                'backup_status' => $target->backup_status, 'backup_error' => $target->backup_error,
                'supported' => $this->backups->family($target) !== null,
                'job' => $job ? ['id' => $job->id, 'status' => $job->status, 'created_at' => $job->created_at?->toIso8601String(), 'error' => $job->error] : null,
            ] : null,
            'schedule' => config('automation.backup.at') ?: null,
        ]);
    }

    /** Jetzt sichern */
    public function fetch(Request $request, Device $device): JsonResponse
    {
        $this->authorizeConfigs($request, $device);
        $target = AutomationJobs::targetFor($device);
        abort_unless($target, 422, __('Für dieses Gerät ist kein SSH-Zugang hinterlegt.'));
        try {
            $job = $this->backups->queue($target, $request->user());
        } catch (AutomationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => ['job_id' => $job->id, 'status' => $job->status]], 202);
    }

    /** Ein Stand; mit download=1 als Textdatei */
    public function show(Request $request, DeviceConfig $config): JsonResponse|Response
    {
        $this->authorizeConfigs($request, $config->device);
        if ($request->boolean('download')) {
            return $this->text($config->content."\n", $this->fileName($config, 'cfg'));
        }

        return response()->json(['data' => $config->toApi() + ['content' => $config->content]]);
    }

    /** Unterschied zu against (Standard: Vorversion); format=unified liefert einen Unified Diff als Text */
    public function diff(Request $request, DeviceConfig $config): JsonResponse|Response
    {
        $this->authorizeConfigs($request, $config->device);
        $data = $request->validate(['against' => ['nullable', 'uuid'], 'format' => ['nullable', 'in:json,unified'], 'context' => ['nullable', 'integer', 'min:0', 'max:50']]);
        $other = isset($data['against'])
            ? DeviceConfig::query()->where('device_id', $config->device_id)->findOrFail($data['against'])
            : $config->previous();
        abort_unless($other, 404, __('Es gibt keinen älteren Stand zum Vergleich.'));
        [$from, $to] = [$other->fetched_at, $other->id] < [$config->fetched_at, $config->id] ? [$other, $config] : [$config, $other];

        if (($data['format'] ?? 'json') === 'unified') {
            $label = fn (DeviceConfig $c) => $config->device->name.' '.$c->fetched_at->toIso8601String();

            return $this->text($this->backups->unified($from->content, $to->content, $label($from), $label($to)), $this->fileName($to, 'diff'));
        }

        return response()->json(['data' => ['from' => $from->toApi(), 'to' => $to->toApi()]
            + $this->backups->diff($from->content, $to->content, (int) ($data['context'] ?? 3))]);
    }

    private function authorizeConfigs(Request $request, Device $device): void
    {
        $this->authorize('view', $device->customer);
        abort_unless($request->user()->can(Permissions::AUTOMATION_EXECUTE) || $request->user()->can(Permissions::INTEGRATIONS_MANAGE), 403,
            __('Konfigurationen sehen nur Benutzer mit SSH-Rechten.'));
    }

    private function text(string $body, string $name): Response
    {
        return response($body, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function fileName(DeviceConfig $config, string $ext): string
    {
        return Str::slug($config->device->name).'-'.$config->fetched_at->format('Ymd-His').'.'.$ext;
    }
}
