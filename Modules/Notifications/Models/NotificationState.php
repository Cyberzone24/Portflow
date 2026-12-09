<?php

namespace Modules\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

/** Schlüssel-Wert-Zustand der Überwachung (Cursor, letzter Status, Entprellung) */
class NotificationState extends Model
{
    public const CREATED_AT = null;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'value'];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $state = self::query()->find($key);

        return $state ? $state->value : $default;
    }

    public static function put(string $key, mixed $value): void
    {
        self::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
