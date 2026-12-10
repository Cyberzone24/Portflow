<?php

namespace Modules\Network\Services;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Modules\Network\Models\CustomField;

/** Prüft ein eigenes Feld, auch wenn es fehlt (Pflichtfeld) */
class CustomValueRule implements DataAwareRule, ValidationRule
{
    public bool $implicit = true;

    private array $data = [];

    public function __construct(private CustomField $field, private bool $partial) {}

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $present = Arr::has($this->data, $attribute);
        $empty = $value === null || (is_string($value) && trim($value) === '');
        if ($empty) {
            if ($this->field->required && ($present || ! $this->partial)) {
                $fail(__(':label ist ein Pflichtfeld.', ['label' => $this->field->label]));
            }

            return;
        }
        if ($problem = CustomFields::problem($this->field, $value)) {
            $fail($problem);
        }
    }
}
