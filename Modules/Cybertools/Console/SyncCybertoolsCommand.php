<?php

namespace Modules\Cybertools\Console;

use Illuminate\Console\Command;
use Modules\Cybertools\Services\CybertoolsSync;

class SyncCybertoolsCommand extends Command
{
    protected $signature = 'cybertools:sync {--full : Alles neu abgleichen statt nur Änderungen}';

    protected $description = 'Kunden, Verträge und Inventar aus Cybertools übernehmen, Doku-Links setzen';

    public function handle(CybertoolsSync $sync): int
    {
        if (! config('cybertools.enabled')) {
            $this->warn('Cybertools ist nicht eingerichtet (CYBERTOOLS_URL und CYBERTOOLS_TOKEN in der .env).');

            return self::FAILURE;
        }

        $result = $sync->run((bool) $this->option('full'));
        $rows = [];
        foreach ($result as $resource => $r) {
            $stats = collect($r['stats'] ?? [])->map(fn ($v, $k) => "{$k}=".(is_bool($v) ? ($v ? 'ja' : 'nein') : $v))->implode(' ');
            $rows[] = [$resource, $r['ok'] ? 'ok' : 'Fehler', $stats, $r['error'] ?? ''];
        }
        $this->table(['Bereich', 'Status', 'Zahlen', 'Fehler'], $rows);

        return collect($result)->every(fn ($r) => $r['ok']) ? self::SUCCESS : self::FAILURE;
    }
}
