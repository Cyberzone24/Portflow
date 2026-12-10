<?php

namespace Modules\Security\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\JournalEntry;
use Modules\Security\Checks\CheckContext;
use Modules\Security\Checks\Rule;
use Modules\Security\Models\CheckRun;
use Modules\Security\Models\Finding;
use Modules\Security\Models\RuleSetting;

/**
 * Führt alle aktiven Regeln für einen Kunden aus und gleicht die Befunde ab:
 * neu → offen, wieder aufgetreten → offen, nicht mehr gefunden → behoben,
 * akzeptiert bleibt akzeptiert bis zum Ablaufdatum. Abgeschaltete Regeln werden nicht ausgewertet,
 * ihre Befunde bleiben unverändert (und werden in der Liste ausgeblendet).
 */
class CheckRunner
{
    public function __construct(private RuleRegistry $registry) {}

    public function run(Customer $customer, string $trigger = 'manual', ?int $userId = null): CheckRun
    {
        $run = CheckRun::create(['customer_id' => $customer->id, 'trigger' => $trigger, 'user_id' => $userId, 'started_at' => now()]);
        $stats = ['rules' => 0, 'findings' => 0, 'new' => 0, 'reopened' => 0, 'fixed' => 0, 'acceptance_expired' => 0, 'errors' => []];
        $settings = RuleSetting::query()->where('customer_id', $customer->id)->get()->keyBy('rule');
        $context = new CheckContext($customer);

        foreach ($this->registry->all() as $key => $rule) {
            $setting = $settings->get($key);
            if ($setting && ! $setting->enabled) {
                continue;
            }
            $stats['rules']++;
            try {
                $hits = iterator_to_array($rule->evaluate($context, array_replace($rule->defaults(), $setting?->options ?? [])), false);
                DB::transaction(function () use ($customer, $rule, $hits, &$stats) {
                    $this->reconcile($customer, $rule, $hits, $stats);
                });
            } catch (\Throwable $e) {
                // Eine fehlerhafte Regel darf die anderen nicht blockieren
                Log::error('Prüfregel fehlgeschlagen', ['rule' => $key, 'customer' => $customer->id, 'exception' => $e]);
                $stats['errors'][$key] = $e->getMessage();
            }
        }

        $run->update(['finished_at' => now(), 'stats' => $stats, 'error' => $stats['errors'] ? implode("\n", $stats['errors']) : null]);

        return $run;
    }

    private function reconcile(Customer $customer, Rule $rule, array $hits, array &$stats): void
    {
        $now = now();
        $existing = Finding::query()->where('customer_id', $customer->id)->where('rule', $rule->key())->get()->keyBy('fingerprint');
        $seen = [];

        foreach ($hits as $hit) {
            $fingerprint = (string) $hit['fingerprint'];
            if (isset($seen[$fingerprint])) {
                continue;
            }
            $seen[$fingerprint] = true;
            $stats['findings']++;

            $subject = $hit['subject'] ?? null;
            $values = [
                'source' => $hit['source'] ?? 'check',
                'rule_version' => $rule->version(),
                'severity' => $hit['severity'] ?? $rule->severity(),
                'title' => mb_substr($hit['title'], 0, 255),
                'details' => $hit['details'] ?? null,
                'subject_type' => $subject instanceof Model ? class_basename($subject) : ($hit['subject_type'] ?? null),
                'subject_id' => $subject instanceof Model ? (string) $subject->getKey() : ($hit['subject_id'] ?? null),
                'subject_label' => $hit['subject_label'] ?? ($subject->name ?? null),
                'site_id' => $hit['site_id'] ?? null,
                'host' => $hit['host'] ?? null,
                'service' => $hit['service'] ?? null,
                'cve' => $hit['cve'] ?? null,
                'data' => $hit['data'] ?? null,
                'last_seen_at' => $now,
            ];

            /** @var Finding|null $finding */
            $finding = $existing->get($fingerprint);
            if (! $finding) {
                Finding::create($values + ['customer_id' => $customer->id, 'rule' => $rule->key(), 'fingerprint' => $fingerprint, 'status' => 'open', 'first_seen_at' => $now]);
                $stats['new']++;

                continue;
            }
            if ($finding->status === 'fixed') {
                $values += ['status' => 'open', 'fixed_at' => null];
                $stats['reopened']++;
            } elseif ($finding->status === 'accepted' && $finding->accepted_until && $finding->accepted_until->isPast() && ! $finding->accepted_until->isToday()) {
                $values += ['status' => 'open'];
                $stats['acceptance_expired']++;
                JournalEntry::record($finding, $customer->id, 'check', 'finding_reopened', __('Akzeptanz abgelaufen: :title', ['title' => $finding->title]));
            }
            $finding->update($values);
        }

        foreach ($existing as $fingerprint => $finding) {
            if (! isset($seen[$fingerprint]) && $finding->status !== 'fixed') {
                $finding->update(['status' => 'fixed', 'fixed_at' => $now]);
                $stats['fixed']++;
            }
        }
    }
}
