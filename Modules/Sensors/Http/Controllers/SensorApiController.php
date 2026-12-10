<?php

namespace Modules\Sensors\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Modules\Sensors\Models\Sensor;
use Modules\Sensors\Models\SensorJob;
use Modules\Sensors\Services\DiscoveryResults;
use Modules\Sensors\Services\SensorJobs;

/** Maschinen-API: Enrollment, Heartbeat, Jobs abholen (Long-Polling), Ergebnisse liefern */
class SensorApiController extends Controller
{
    /** Einmal-Token gegen dauerhaftes Sensor-Token tauschen */
    public function enroll(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:100'],
            'hostname' => ['nullable', 'string', 'max:255'],
            'version' => ['nullable', 'string', 'max:40'],
            'platform' => ['nullable', 'string', 'max:255'],
            'capabilities' => ['nullable', 'array'],
            'capabilities.*' => ['string', 'max:40'],
        ]);
        $sensor = Sensor::query()->where('enrollment_hash', Sensor::hash($data['token']))
            ->where('enrollment_expires_at', '>', now())->whereNull('revoked_at')->first();
        abort_unless($sensor, 401, __('Enrollment-Token ungültig oder abgelaufen.'));

        $sensor->fill(collect($data)->only(['hostname', 'version', 'platform', 'capabilities'])->all() + ['last_seen_at' => now(), 'last_ip' => $request->ip()]);
        $sensor->forceFill(['enrolled_at' => now(), 'enrollment_hash' => null, 'enrollment_expires_at' => null])->save();
        $token = $sensor->issueToken();

        return response()->json(['data' => ['sensor_id' => $sensor->id, 'name' => $sensor->name, 'token' => $token,
            'poll_wait_seconds' => (int) config('sensors.poll_wait_seconds')]], 201);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'hostname' => ['nullable', 'string', 'max:255'],
            'version' => ['nullable', 'string', 'max:40'],
            'platform' => ['nullable', 'string', 'max:255'],
            'capabilities' => ['nullable', 'array'],
        ]);
        $sensor = $this->sensor($request);
        $sensor->fill(array_filter($data, fn ($v) => $v !== null))->save();

        return response()->json(['data' => ['sensor_id' => $sensor->id, 'name' => $sensor->name, 'server_time' => now()->toIso8601String(),
            'open_jobs' => SensorJob::query()->where('sensor_id', $sensor->id)->where('status', 'queued')->count()]]);
    }

    /** Neues Token, altes sofort ungültig */
    public function rotate(Request $request): JsonResponse
    {
        return response()->json(['data' => ['token' => $this->sensor($request)->issueToken()]]);
    }

    /** Nächsten Job abholen; wartet bis zu „wait“ Sekunden (Long-Polling), sonst 204 */
    public function next(Request $request, SensorJobs $jobs): JsonResponse|Response
    {
        $sensor = $this->sensor($request);
        $wait = min((int) $request->query('wait', (string) config('sensors.poll_wait_seconds')), (int) config('sensors.poll_wait_seconds'));
        $deadline = microtime(true) + max(0, $wait);

        do {
            if ($job = $jobs->claim($sensor)) {
                return response()->json(['data' => [
                    // Zugangsdaten ergänzt der Job-Typ erst hier (nur im Speicher des Sensors); Scans brauchen keine
                    'id' => $job->id, 'type' => $job->type, 'params' => $jobs->paramsForSensor($job), 'created_at' => $job->created_at->toIso8601String(),
                ]]);
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            usleep(1_000_000);
        } while (! connection_aborted());

        return response()->noContent();
    }

    public function result(Request $request, SensorJob $job, DiscoveryResults $results): JsonResponse
    {
        $sensor = $this->sensor($request);
        abort_unless($job->sensor_id === $sensor->id, 404);
        abort_unless($job->status === 'running', 409, __('Job ist nicht (mehr) in Arbeit: :status', ['status' => $job->status]));
        $data = $request->validate([
            'status' => ['required', Rule::in(['done', 'failed'])],
            'error' => ['nullable', 'string', 'max:20000'],
            'result' => ['nullable', 'array'],
            'result.hosts' => ['nullable', 'array', 'max:65536'],
            'result.findings' => ['nullable', 'array', 'max:5000'],
        ]);

        // Vollständiges Ergebnis: validated() enthielte nur die Unterschlüssel mit eigener Regel (result.hosts)
        $result = (array) $request->input('result', []);
        $handler = SensorJobs::handler($job->type);
        $job = $handler
            ? $handler->finish($job, $data['status'], $result, $data['error'] ?? null)
            : $results->finish($job, $data['status'], $result, $data['error'] ?? null);

        return response()->json(['data' => ['id' => $job->id, 'status' => $job->status, 'result' => $job->result]]);
    }

    private function sensor(Request $request): Sensor
    {
        return $request->attributes->get('sensor');
    }
}
