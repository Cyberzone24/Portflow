<?php

namespace Modules\Network\Services;

use Closure;
use Illuminate\Support\Collection;
use Modules\Network\Models\CustomField;

/**
 * Eigene Felder (#59): Definitionen laden (global + Kunde), Werte prüfen und normalisieren.
 * Werte liegen als JSON in der Spalte „custom“ am Objekt; leere Werte entfernen den Schlüssel.
 */
class CustomFields
{
    /** @return Collection<int, CustomField> */
    public static function definitions(string $entity, ?string $customerId): Collection
    {
        return CustomField::query()->where('entity', $entity)
            ->where(fn ($q) => $q->whereNull('customer_id')->when($customerId, fn ($q) => $q->orWhere('customer_id', $customerId)))
            ->orderBy('sort')->orderBy('label')->get();
    }

    /** Validierungsregeln für „custom“ und „custom.*“ (partial = Änderung, Pflichtfelder nur, wenn mitgeschickt) */
    public static function rules(string $entity, ?string $customerId, bool $partial = false): array
    {
        $defs = self::definitions($entity, $customerId);
        $rules = ['custom' => ['sometimes', 'nullable', 'array', function (string $attribute, mixed $value, Closure $fail) use ($defs) {
            $unknown = array_diff(array_keys((array) $value), $defs->pluck('key')->all());
            if ($unknown) {
                $fail(__('Unbekannte Felder: :fields.', ['fields' => implode(', ', $unknown)]));
            }
        }]];
        foreach ($defs as $field) {
            $rules["custom.{$field->key}"] = [new CustomValueRule($field, $partial)];
        }

        return $rules;
    }

    /** Neue Werte in die vorhandenen übernehmen; null bzw. leer entfernt das Feld */
    public static function merge(?array $current, ?array $input, string $entity, ?string $customerId): ?array
    {
        $defs = self::definitions($entity, $customerId)->keyBy('key');
        $result = $current ?? [];
        foreach ($input ?? [] as $key => $value) {
            $field = $defs->get($key);
            $normalized = $field ? self::normalize($field, $value) : null;
            if ($normalized === null) {
                unset($result[$key]);
            } else {
                $result[$key] = $normalized;
            }
        }
        ksort($result);

        return $result ?: null;
    }

    public static function normalize(CustomField $field, mixed $value): mixed
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return match ($field->type) {
            'number' => (fn ($n) => floor($n) == $n && abs($n) < PHP_INT_MAX ? (int) $n : $n)((float) str_replace(',', '.', (string) $value)),
            'bool' => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? in_array(mb_strtolower((string) $value), ['ja', 'j', 'yes', 'x'], true),
            default => trim((string) $value),
        };
    }

    /** Fehlermeldung für einen Wert oder null, wenn er passt */
    public static function problem(CustomField $field, mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return __(':label: ungültiger Wert.', ['label' => $field->label]);
        }
        $text = trim((string) $value);

        return match ($field->type) {
            'text' => mb_strlen($text) > 1000 ? __(':label: höchstens 1000 Zeichen.', ['label' => $field->label]) : null,
            'number' => is_numeric(str_replace(',', '.', $text)) ? null : __(':label: keine Zahl.', ['label' => $field->label]),
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) && checkdate((int) substr($text, 5, 2), (int) substr($text, 8, 2), (int) substr($text, 0, 4))
                ? null : "{$field->label}: Datum im Format JJJJ-MM-TT.",
            'select' => in_array($text, $field->options ?? [], true) ? null : __(':label: nur :options.', ['label' => $field->label, 'options' => implode(', ', $field->options ?? [])]),
            'url' => filter_var($text, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $text) && mb_strlen($text) <= 2000 ? null : __(':label: keine gültige http(s)-Adresse.', ['label' => $field->label]),
            'bool' => is_bool($value) || in_array(mb_strtolower($text), ['1', '0', 'true', 'false', 'ja', 'nein', 'j', 'n', 'yes', 'no', 'x'], true) ? null : __(':label: ja oder nein.', ['label' => $field->label]),
            default => null,
        };
    }
}
