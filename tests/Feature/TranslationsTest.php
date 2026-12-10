<?php

namespace Tests\Feature;

use App\Services\CustomerStats;
use Modules\Automation\Models\AutomationBatch;
use Modules\Automation\Models\AutomationChange;
use Modules\Network\Models\CustomField;
use Modules\Network\Models\LifecycleEvent;
use Modules\Network\Models\Location;
use Modules\Network\Models\Wlan;
use Modules\Network\Services\ConnectionSuggestions;
use Modules\Network\Services\Exchange\Schema;
use Modules\Notifications\Models\NotificationPreference;
use Modules\Security\Checks\Rules\ScanInsecureService;
use Modules\Sensors\Models\SensorJob;
use Modules\Snmp\Services\SnmpOids;
use Modules\Unifi\Services\UnifiProbe;
use Modules\UserManagement\Support\Permissions;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * Übersetzungen der API (#11): Jeder Text in __('…') und jede Beschriftung aus Konstanten bzw. Konfiguration
 * braucht eine englische Fassung in lang/en.json, mit denselben Platzhaltern. Fehlende Schlüssel als JSON:
 *   I18N_DUMP=1 php artisan test --filter=TranslationsTest
 */
class TranslationsTest extends TestCase
{
    public function test_every_backend_text_has_an_english_translation(): void
    {
        $en = json_decode(file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        $keys = array_unique([...$this->calls(), ...$this->labels()]);
        $missing = array_values(array_filter($keys, fn ($k) => ! array_key_exists($k, $en)));
        sort($missing);

        if (getenv('I18N_DUMP')) {
            fwrite(STDERR, json_encode($missing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
        }
        $this->assertSame([], $missing, 'Ohne englische Übersetzung in lang/en.json');

        $placeholders = fn (string $s) => collect(preg_match_all('/:([a-z_]\w*)/i', $s, $m) ? $m[1] : [])->sort()->values()->all();
        $wrong = collect($keys)->filter(fn ($k) => $placeholders($k) !== $placeholders($en[$k]))->values()->all();
        $this->assertSame([], $wrong, 'Platzhalter weichen ab');

        $unused = array_values(array_diff(array_keys($en), $keys));
        $this->assertSame([], $unused, 'Nicht mehr verwendet (aus lang/en.json entfernen)');
    }

    public function test_api_answers_in_the_requested_language(): void
    {
        $this->getJson('/api/v1/network/meta', ['Accept-Language' => 'en'])->assertUnauthorized();
        $this->postJson('/login-spa', ['login' => '', 'password' => ''], ['Accept-Language' => 'en'])
            ->assertUnprocessable()->assertJsonPath('errors.login.0', 'The login field is required.');
        $this->postJson('/login-spa', ['login' => '', 'password' => ''], ['Accept-Language' => 'de'])
            ->assertUnprocessable()->assertJsonPath('errors.login.0', 'Login muss ausgefüllt werden.');
    }

    /** Schlüssel aus __('…') in app/ und Modules/ (ohne Tests) */
    private function calls(): array
    {
        $keys = [];
        foreach ([app_path(), base_path('Modules')] as $dir) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir)) as $file) {
                if (! str_ends_with($file, '.php') || str_contains($file, '/Tests/')) {
                    continue;
                }
                $tokens = token_get_all(file_get_contents($file));
                foreach ($tokens as $i => $t) {
                    if (is_array($t) && $t[0] === T_STRING && $t[1] === '__' && ($tokens[$i + 1] ?? null) === '('
                        && is_array($tokens[$i + 2] ?? null) && $tokens[$i + 2][0] === T_CONSTANT_ENCAPSED_STRING) {
                        $keys[] = stripcslashes(substr($tokens[$i + 2][1], 1, -1));
                    }
                }
            }
        }

        return $keys;
    }

    /** Beschriftungen, die bei der Ausgabe übersetzt werden (Labels::tr bzw. __(KONSTANTE[…])) */
    private function labels(): array
    {
        $private = fn (string $class, string $name) => (new ReflectionClassConstant($class, $name))->getValue();
        $schema = collect(Schema::ENTITIES)->flatMap(fn ($e) => [$e['label'], ...array_values($e['columns'])]);
        $automation = collect(config('automation.templates'))->flatMap(fn ($t) => [$t['label'], ...array_column($t['variables'], 'label')]);

        return collect([
            config('network.device_types'), config('network.port_types'), config('network.statuses'),
            config('automation.strategies'), array_column(config('automation.profiles'), 'label'), $automation->all(),
            Location::TYPES, LifecycleEvent::EVENTS, Wlan::SECURITY, CustomField::ENTITIES, CustomField::TYPES,
            AutomationBatch::STATUSES, AutomationChange::STATUSES, SensorJob::TYPES, SensorJob::STATUSES,
            NotificationPreference::LEVELS, SnmpOids::MODULES, Permissions::ALL, CustomerStats::SERIES, $schema->all(),
            $private(ConnectionSuggestions::class, 'NEAR'), $private(ConnectionSuggestions::class, 'COMMON'),
            array_column(ScanInsecureService::INSECURE, 0), array_column(UnifiProbe::CAPABILITIES, 0),
        ])->flatten()->filter(fn ($v) => is_string($v) && preg_match('/\p{L}{2}/u', $v))->values()->all();
    }
}
