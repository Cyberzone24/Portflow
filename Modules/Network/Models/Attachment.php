<?php

namespace Modules\Network\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Modules\Network\Models\Concerns\BelongsToCustomer;

/**
 * Anhang an einem Gerät oder Ort. Beim Löschen über das Modell wird die Datei entfernt; Dateien, deren
 * Zeile per Kaskade (Standort gelöscht) verschwunden ist, räumt „attachments:prune“ auf.
 */
class Attachment extends Model
{
    use BelongsToCustomer, HasUuids;

    public const DIRECTORY = 'attachments';

    protected $fillable = ['id', 'customer_id', 'device_id', 'location_id', 'disk', 'path', 'name', 'mime', 'size', 'width', 'height', 'description', 'uploaded_by'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'width' => 'integer', 'height' => 'integer'];
    }

    protected static function booted(): void
    {
        static::deleted(fn (self $a) => Storage::disk($a->disk)->delete($a->path));
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function subject(): Device|Location|null
    {
        return $this->device_id ? $this->device : $this->location;
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/') && in_array($this->mime, config('network.attachments.inline_mimes', []), true);
    }

    /** Darf im Browser angezeigt werden (Bild, PDF); alles andere nur als Download */
    public function isInline(): bool
    {
        return in_array($this->mime, config('network.attachments.inline_mimes', []), true);
    }

    public function toApi(): array
    {
        return $this->only(['id', 'device_id', 'location_id', 'name', 'mime', 'size', 'width', 'height', 'description']) + [
            'image' => $this->isImage(),
            'inline' => $this->isInline(),
            'url' => "/api/v1/attachments/{$this->id}/file",
            'download_url' => "/api/v1/attachments/{$this->id}/file?download=1",
            'uploaded_by' => $this->uploader?->name,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
