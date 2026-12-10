<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Network\Models\Attachment;
use Modules\Network\Models\Device;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Models\Location;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anhänge an Geräten und Orten. Dateien liegen nicht öffentlich und werden nur hier ausgeliefert,
 * nach derselben Rechteprüfung wie das Objekt selbst (DEV B-08: Downloads endeten mit 403).
 */
class AttachmentController extends Controller
{
    public function forDevice(Device $device): JsonResponse
    {
        return $this->list($device, 'device_id');
    }

    public function forLocation(Location $location): JsonResponse
    {
        return $this->list($location, 'location_id');
    }

    public function storeForDevice(Request $request, Device $device): JsonResponse
    {
        $this->authorize('update', $device);
        $request->validate($this->uploadRules(), $this->uploadMessages());

        return $this->store($request, $device, 'device_id');
    }

    public function storeForLocation(Request $request, Location $location): JsonResponse
    {
        $this->authorize('update', $location);
        $request->validate($this->uploadRules(), $this->uploadMessages());

        return $this->store($request, $location, 'location_id');
    }

    /** Datei ausliefern: Bilder und PDF inline (Vorschau), alles andere als Download */
    public function file(Request $request, Attachment $attachment): Response
    {
        $this->authorize('view', $attachment);
        $disk = Storage::disk($attachment->disk);
        abort_unless($disk->exists($attachment->path), 404, __('Die Datei ist nicht mehr vorhanden.'));

        $inline = $attachment->isInline() && ! $request->boolean('download');
        $headers = [
            'Content-Type' => $inline ? $attachment->mime : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ];
        if ($attachment->isImage()) {
            $headers['Content-Security-Policy'] = "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'";
        }

        return $disk->response($attachment->path, $attachment->name, $headers, $inline ? 'inline' : 'attachment');
    }

    public function update(Request $request, Attachment $attachment): JsonResponse
    {
        $this->authorize('update', $attachment);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        if (isset($data['name'])) {
            // Endung bleibt, damit der Download sich weiter richtig öffnet
            $ext = pathinfo($attachment->name, PATHINFO_EXTENSION);
            $data['name'] = $this->cleanName($data['name']);
            if ($ext !== '' && strtolower(pathinfo($data['name'], PATHINFO_EXTENSION)) !== strtolower($ext)) {
                $data['name'] .= '.'.$ext;
            }
        }
        $attachment->update($data);

        return response()->json(['data' => $attachment->load('uploader')->toApi()]);
    }

    public function destroy(Attachment $attachment): JsonResponse
    {
        $this->authorize('delete', $attachment);
        if ($subject = $attachment->subject()) {
            JournalEntry::record($subject, $attachment->customer_id, 'ui', 'attachment_deleted', __('Anhang gelöscht: :name', ['name' => $attachment->name]));
        }
        $attachment->delete();

        return response()->json(null, 204);
    }

    private function list(Device|Location $subject, string $column): JsonResponse
    {
        $this->authorize('view', $subject);
        $items = Attachment::query()->where($column, $subject->id)->with('uploader')->latest()->get();

        return response()->json([
            'data' => $items->map->toApi(),
            'meta' => [
                'can_edit' => request()->user()->can('update', $subject),
                'max_kb' => (int) config('network.attachments.max_kb'),
                'extensions' => config('network.attachments.extensions'),
            ],
        ]);
    }

    private function uploadRules(): array
    {
        $config = config('network.attachments');

        return [
            'file' => ['required', 'file', 'max:'.(int) $config['max_kb'], 'extensions:'.implode(',', $config['extensions'])],
            'description' => ['nullable', 'string', 'max:500'],
        ];
    }

    private function uploadMessages(): array
    {
        return ['file.extensions' => __('Dieser Dateityp ist nicht erlaubt. Erlaubt: :extensions.', ['extensions' => implode(', ', config('network.attachments.extensions'))])];
    }

    /** Ablegen nach Prüfung von Rechten und Feldern in der aufrufenden Aktion */
    private function store(Request $request, Device|Location $subject, string $column): JsonResponse
    {
        $config = config('network.attachments');
        if (Attachment::query()->where($column, $subject->id)->count() >= (int) $config['per_object']) {
            throw ValidationException::withMessages(['file' => __('Höchstens :per_object Anhänge je Objekt.', ['per_object' => $config['per_object']])]);
        }

        $file = $request->file('file');
        $mime = $file->getMimeType() ?: 'application/octet-stream';     // aus dem Inhalt, nicht vom Browser
        [$width, $height] = str_starts_with($mime, 'image/') ? (@getimagesize($file->getRealPath()) ?: [null, null]) : [null, null];
        $id = (string) Str::uuid7();
        $ext = strtolower($file->getClientOriginalExtension());
        $path = $file->storeAs(Attachment::DIRECTORY.'/'.$subject->customer_id, $id.($ext !== '' ? '.'.$ext : ''), $config['disk']);
        abort_if($path === false, 500, __('Die Datei konnte nicht gespeichert werden.'));

        $attachment = Attachment::create([
            'id' => $id,
            'customer_id' => $subject->customer_id,
            $column => $subject->id,
            'disk' => $config['disk'],
            'path' => $path,
            'name' => $this->cleanName($file->getClientOriginalName()),
            'mime' => $mime,
            'size' => $file->getSize(),
            'width' => $width,
            'height' => $height,
            'description' => $request->input('description'),
            'uploaded_by' => $request->user()->id,
        ]);
        JournalEntry::record($subject, $subject->customer_id, 'ui', 'attachment_added', __('Anhang hinzugefügt: :name', ['name' => $attachment->name]));

        return response()->json(['data' => $attachment->load('uploader')->toApi()], 201);
    }

    private function cleanName(string $name): string
    {
        // Keine Pfade und Steuerzeichen im angezeigten Dateinamen
        $name = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '_', basename(str_replace('\\', '/', $name))));

        return Str::limit($name !== '' ? $name : 'datei', 200, '');
    }
}
