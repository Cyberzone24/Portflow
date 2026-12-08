<?php

namespace Modules\Security\Services;

use Illuminate\Support\Collection;
use Modules\Security\Checks\Rule;

class RuleRegistry
{
    /** @var array<string, Rule>|null */
    private ?array $rules = null;

    /** @return array<string, Rule> */
    public function all(): array
    {
        if ($this->rules === null) {
            $this->rules = [];
            foreach (config('security.rules', []) as $class) {
                /** @var Rule $rule */
                $rule = app($class);
                $this->rules[$rule->key()] = $rule;
            }
        }

        return $this->rules;
    }

    public function get(string $key): ?Rule
    {
        return $this->all()[$key] ?? null;
    }

    /** Katalog für API und Oberfläche */
    public function catalogue(): Collection
    {
        return collect($this->all())->map(fn (Rule $r) => [
            'key' => $r->key(), 'name' => $r->name(), 'description' => $r->description(),
            'severity' => $r->severity(), 'version' => $r->version(), 'defaults' => (object) $r->defaults(),
        ])->values();
    }
}
