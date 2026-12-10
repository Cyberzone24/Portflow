<?php

namespace Modules\Automation\Services;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Network\Models\DevicePort;
use Modules\Network\Services\CableTrace;
use Modules\Network\Services\NetworkGraph;

/**
 * Vorlagen rendern (DEV Automation::renderTemplate), aber mit strenger Prüfung jeder Variable:
 * Werte landen 1:1 in einer CLI-Sitzung, deshalb keine Steuerzeichen, kein „?“ (Hilfe in VRP/IOS), nur ASCII.
 */
class AutomationTemplates
{
    public const INTERFACE_PATTERN = '#^[A-Za-z][A-Za-z0-9\-/.:]{0,63}$#';

    /** @return array<string, array> */
    public function profiles(): array
    {
        return config('automation.profiles', []);
    }

    public function profile(string $key): array
    {
        return $this->profiles()[$key] ?? throw new AutomationException(__('Unbekanntes Profil „:key“.', ['key' => $key]));
    }

    /** Vorlagen, die es für die Familie des Profils gibt (ohne Profil: alle) */
    public function templates(?string $profile = null): array
    {
        $family = $profile ? ($this->profiles()[$profile]['family'] ?? null) : null;

        return collect(config('automation.templates', []))
            ->filter(fn ($t) => ! $family || ! empty($t['commands'][$family]))
            ->map(fn ($t) => [
                'label' => __($t['label']),
                'scope' => $t['scope'] ?? 'port',
                'variables' => collect($t['variables'])->map(fn ($v) => ['label' => __($v['label']), 'type' => $v['type'], 'required' => (bool) ($v['required'] ?? false)])->all(),
                'rollback' => ! empty($t['rollback']),
                'requires' => $t['requires'] ?? null,
            ])->all();
    }

    /** Für Anzeige und Sensor: Profil ohne Anzeigefelder */
    public function sessionProfile(string $key): array
    {
        $p = $this->profile($key);

        return [
            'prompt' => $p['prompt'] ?? null, 'pre' => $p['pre'] ?? [], 'enter' => $p['enter'] ?? [], 'commit' => $p['commit'] ?? [],
            'discard' => $p['discard'] ?? [], 'exit' => $p['exit'] ?? [], 'save' => $p['save'] ?? [], 'confirm' => $p['confirm'] ?? [],
            'errors' => $p['errors'] ?? null,
        ];
    }

    /**
     * @return array{variables: array<string, string>, commands: list<string>, rollback: list<string>, warnings: list<string>}
     *
     * @throws ValidationException|AutomationException
     */
    public function render(string $profileKey, string $templateKey, array $input, ?DevicePort $port = null): array
    {
        $profile = $this->profile($profileKey);
        $family = $profile['family'];
        $template = config("automation.templates.{$templateKey}") ?? throw new AutomationException(__('Unbekannte Vorlage „:template_key“.', ['template_key' => $templateKey]));
        if (empty($template['commands'][$family])) {
            throw new AutomationException(__('Vorlage „:label“ gibt es für das Profil „:label2“ nicht.', ['label' => $template['label'], 'label2' => $profile['label']]));
        }

        if (($template['requires'] ?? null) === 'poe' && $port && ! self::hasPoe($port)) {
            throw new AutomationException(__('Port „:name“ hat laut Doku und Ist-Daten kein PoE.', ['name' => $port->name]));
        }
        $context = $port ? $this->context($port) : [];
        $vars = [];
        $errors = [];
        foreach ($template['variables'] as $name => $def) {
            $raw = $input[$name] ?? null;
            $raw = is_string($raw) ? trim($raw) : $raw;
            if (($raw === null || $raw === '') && ($def['default'] ?? null) === 'convention' && $port) {
                $raw = $this->convention($context);
            }
            if (($raw === null || $raw === '') && isset($def['default']) && $def['default'] !== 'convention') {
                $raw = $def['default'];
            }
            if (($raw === null || $raw === '') && $name === 'interface' && isset($context['interface'])) {
                $raw = $context['interface'];
            }
            if ($raw === null || $raw === '') {
                if (! empty($def['required'])) {
                    $errors["variables.{$name}"] = (($def['default'] ?? null) === 'convention' && $port ? __(':label fehlt (kein Kabelweg dokumentiert, bitte angeben).', ['label' => $def['label']]) : __(':label fehlt.', ['label' => $def['label']]));
                }
                $vars[$name] = '';

                continue;
            }
            try {
                $vars[$name] = $this->value($def['type'], $raw, $profile['vlan_list'] ?? 'huawei');
            } catch (AutomationException $e) {
                $errors["variables.{$name}"] = "{$def['label']}: {$e->getMessage()}";
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $warnings = [];
        $all = $vars + array_filter($context, fn ($k) => str_starts_with($k, 'prev_'), ARRAY_FILTER_USE_KEY);
        $commands = $this->lines($template['commands'][$family], $all);
        $rollback = [];
        if (! empty($template['rollback'][$family])) {
            $missing = array_filter($template['rollback_requires'] ?? [], fn ($k) => ($all[$k] ?? '') === '');
            if ($missing) {
                $warnings[] = __('Kein Rückbau möglich: Ist-Zustand des Ports unbekannt (erst per SNMP oder UniFi abgleichen).');
            } else {
                $rollback = $this->lines($template['rollback'][$family], $all);
            }
        }
        if ($port && $port->observed_name && isset($vars['interface']) && $vars['interface'] !== $port->observed_name) {
            $warnings[] = __('Interface „:interface“ weicht vom beobachteten Namen „:observed_name“ ab.', ['interface' => $vars['interface'], 'observed_name' => $port->observed_name]);
        }

        return ['variables' => $vars, 'commands' => $commands, 'rollback' => $rollback, 'warnings' => $warnings];
    }

    /** PoE am Port: dokumentiert oder vom Gerät gemeldet (Leistung bzw. PoE-Status) */
    public static function hasPoe(DevicePort $port): bool
    {
        return $port->poe || $port->poe_power_w > 0 || filled($port->poe_status);
    }

    /** Befehle mit Sensor-Anweisungen (@pause, @commit) brauchen einen Sensor, der sie kennt */
    public static function usesDirectives(array $commands): bool
    {
        return (bool) array_filter($commands, fn ($c) => str_starts_with((string) $c, '@'));
    }

    /** Ganze Sitzung zur Anzeige: Vorbereitung, Konfigurationsmodus, Befehle, Commit, Verlassen, Speichern */
    public function session(string $profileKey, array $commands, bool $save = true): array
    {
        $p = $this->sessionProfile($profileKey);

        return [...$p['pre'], ...$p['enter'], ...$commands, ...$p['commit'], ...$p['exit'], ...($save ? $p['save'] : [])];
    }

    /**
     * Soll des Ports als Vorlage: nur ungetaggtes VLAN → Access, sonst Trunk mit PVID.
     *
     * @return array{0: string, 1: array}
     */
    public function fromExpected(DevicePort $port): array
    {
        $expected = $port->vlans()->where('is_expected', true)->get();
        if ($expected->isEmpty()) {
            throw new AutomationException(__('Für Port „:name“ sind keine Soll-VLANs dokumentiert.', ['name' => $port->name]));
        }
        $untagged = $expected->where('tagged', false)->pluck('vlan');
        $tagged = $expected->where('tagged', true)->pluck('vlan');
        if ($untagged->count() > 1) {
            throw new AutomationException(__('Port „:name“: mehr als ein ungetaggtes VLAN im Soll.', ['name' => $port->name]));
        }

        return $tagged->isEmpty()
            ? ['set_port_pvid', ['vlan_id' => (string) $untagged->first()]]
            : ['set_trunk_allowed_vlans', ['allowed_vlans' => $tagged->merge($untagged)->unique()->sort()->implode(','), 'pvid' => (string) ($untagged->first() ?? '')]];
    }

    /** Werte aus dem Port: Interface-Name, Ist-Zustand für den Rückbau, Kabelweg für die Beschreibung */
    public function context(DevicePort $port): array
    {
        $port->loadMissing('vlans', 'device');
        $observedUntagged = $port->vlans->where('is_expected', false)->where('tagged', false)->pluck('vlan');
        $ctx = [
            'interface' => $port->observed_name ?: $port->name,
            'port' => $port->name,
            'device' => $port->device->name,
            'prev_vlan_id' => $observedUntagged->count() === 1 ? (string) $observedUntagged->first() : '',
            'prev_admin_up' => $port->admin_status === 'up' ? '1' : '',
            'prev_admin_down' => $port->admin_status === 'down' ? '1' : '',
            'patch' => '', 'outlet' => '', 'remote' => '', 'location' => '',
        ];
        $trace = (new CableTrace(NetworkGraph::forCustomer($port->device->customer_id)))->fromPort($port->id);
        foreach (array_slice($trace['branches'], 0, 1) as $branch) {
            foreach ($branch as $hop) {
                $node = $hop['port'] ?? null;
                if (! $node) {
                    continue;
                }
                $type = $node['device']['type'] ?? null;
                if ($type === 'patchpanel' && $ctx['patch'] === '') {
                    $ctx['patch'] = "{$node['device']['name']} {$node['name']}";
                } elseif ($type === 'net_outlet' && $ctx['outlet'] === '') {
                    $ctx['outlet'] = $node['device']['name'];
                }
                if (! empty($hop['endpoint'])) {
                    $ctx['remote'] = $node['device']['name'];
                    $ctx['location'] = (string) ($node['device']['location'] ?? '');
                }
            }
        }

        return $ctx;
    }

    /** Beschreibung nach der Konvention, auf erlaubte Zeichen und Länge gebracht */
    public function convention(array $context): string
    {
        $filled = false;
        $text = preg_replace_callback('/\{\{([a-z_]+)\}\}/', function ($m) use ($context, &$filled) {
            $value = (string) ($context[$m[1]] ?? '');
            $filled = $filled || $value !== '';

            return $value;
        }, (string) config('automation.description_convention'));

        // Ohne dokumentierten Kabelweg keine leere Hülle („PF|||“) schreiben
        return $filled ? $this->clean($text) : '';
    }

    private function clean(string $text): string
    {
        $text = preg_replace('/[^\x20-\x3E\x40-\x7E]/', '', Str::ascii($text));

        return trim(mb_substr(preg_replace('/\s+/', ' ', $text), 0, (int) config('automation.description_max', 80)));
    }

    /** @throws AutomationException */
    private function value(string $type, mixed $raw, string $listFormat): string
    {
        $raw = (string) $raw;
        switch ($type) {
            case 'interface':
                if (! preg_match(self::INTERFACE_PATTERN, $raw)) {
                    throw new AutomationException(__('ungültiger Interface-Name.'));
                }

                return $raw;
            case 'vlan':
                if (! ctype_digit($raw) || (int) $raw < 1 || (int) $raw > 4094) {
                    throw new AutomationException(__('VLAN muss zwischen 1 und 4094 liegen.'));
                }

                return (string) (int) $raw;
            case 'vlan_name':
                if (! preg_match('/^[A-Za-z0-9_.\-]{1,31}$/', $raw)) {
                    throw new AutomationException(__('nur Buchstaben, Ziffern, „_“, „-“ und „.“ (höchstens 31 Zeichen).'));
                }

                return $raw;
            case 'seconds':
                if (! ctype_digit($raw) || (int) $raw < 1 || (int) $raw > 120) {
                    throw new AutomationException(__('1 bis 120 Sekunden.'));
                }

                return (string) (int) $raw;
            case 'vlan_list':
                return $this->vlanList($raw, $listFormat);
            case 'text':
                if (preg_match('/[\x00-\x1F\x7F]/', $raw)) {
                    throw new AutomationException(__('Steuerzeichen sind nicht erlaubt.'));
                }
                if (! preg_match('/^[\x20-\x3E\x40-\x7E]+$/', $raw)) {
                    throw new AutomationException(__('nur ASCII ohne „?“ erlaubt.'));
                }
                if (mb_strlen($raw) > (int) config('automation.description_max', 80)) {
                    throw new AutomationException('zu lang.');
                }

                return $raw;
        }
        throw new AutomationException(__('unbekannter Typ „:type“.', ['type' => $type]));
    }

    /** „10,20,30-40“ oder „10 20 30 to 40“ → Profilformat (Huawei: „10 20 30 to 40“, Cisco: „10,20,30-40“) */
    private function vlanList(string $raw, string $format): string
    {
        $text = preg_replace('/\s+to\s+/i', '-', trim($raw));
        $ranges = [];
        foreach (preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (! preg_match('/^(\d{1,4})(?:-(\d{1,4}))?$/', $part, $m)) {
                throw new AutomationException(__('„:part“ ist kein VLAN bzw. Bereich.', ['part' => $part]));
            }
            [$from, $to] = [(int) $m[1], (int) ($m[2] ?? $m[1])];
            if ($from < 1 || $to > 4094 || $from > $to) {
                throw new AutomationException(__('Bereich „:part“ liegt nicht in 1–4094.', ['part' => $part]));
            }
            $ranges[] = [$from, $to];
        }
        if (! $ranges) {
            throw new AutomationException(__('keine VLANs angegeben.'));
        }
        usort($ranges, fn ($a, $b) => $a <=> $b);

        return implode($format === 'cisco' ? ',' : ' ', array_map(
            fn ($r) => $r[0] === $r[1] ? (string) $r[0] : ($format === 'cisco' ? "{$r[0]}-{$r[1]}" : "{$r[0]} to {$r[1]}"), $ranges));
    }

    /** Variablen einsetzen; Zeilen mit leerer Variable entfallen */
    private function lines(array $lines, array $vars): array
    {
        $out = [];
        foreach ($lines as $line) {
            $empty = false;
            $rendered = preg_replace_callback('/\{\{([a-z_]+)\}\}/', function ($m) use ($vars, &$empty) {
                $value = (string) ($vars[$m[1]] ?? '');
                $empty = $empty || $value === '';

                return $value;
            }, $line);
            if (! $empty && trim($rendered) !== '') {
                $out[] = $rendered;
            }
        }

        return $out;
    }
}
