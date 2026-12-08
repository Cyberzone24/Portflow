<?php

namespace Modules\Network\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Network\Services\LegacyImporter;

class ImportLegacyCommand extends Command
{
    protected $signature = 'portflow:import-legacy
        {--customer= : Kundennummer oder ID für alle Daten ohne eigene Region-Zuordnung}
        {--map=* : Region → Kunde, z. B. --map="Kunde Muster GmbH=10042"}
        {--include-templates : Gerätevorlagen als normale Geräte übernehmen}
        {--commit : Übernahme schreiben (ohne: Trockenlauf, alles wird zurückgerollt)}';

    protected $description = 'Bestandsdaten aus einer alten Portflow-Datenbank (DEV/main) übernehmen; Quelle: LEGACY_DB_* in der .env';

    public function handle(): int
    {
        $map = [];
        foreach ((array) $this->option('map') as $entry) {
            if (! str_contains($entry, '=')) {
                $this->error("Ungültige Zuordnung „{$entry}“ (Format: Region=Kundennummer).");

                return self::FAILURE;
            }
            [$region, $customer] = array_map('trim', explode('=', $entry, 2));
            $map[$region] = $customer;
        }

        try {
            $source = DB::connection('legacy');
            LegacyImporter::assertReadable($source);
        } catch (\Throwable $e) {
            $this->error('Quelle nicht lesbar: '.$e->getMessage());

            return self::FAILURE;
        }

        $commit = (bool) $this->option('commit');
        $this->info(($commit ? 'Übernahme' : 'Trockenlauf').' aus '.$source->getDatabaseName().' …');
        $report = (new LegacyImporter('legacy'))->run([
            'customer' => $this->option('customer'), 'map' => $map, 'commit' => $commit, 'include_templates' => (bool) $this->option('include-templates'),
        ]);

        $this->table(['Bereich', 'neu', 'aktualisiert', 'übersprungen'],
            collect($report['counts'])->map(fn ($c, $k) => [$k, $c['created'], $c['updated'], $c['skipped']])->values()->all());
        foreach (array_slice($report['warnings'], 0, 200) as $w) {
            $this->warn('• '.$w);
        }
        if (count($report['warnings']) > 200) {
            $this->warn('… '.(count($report['warnings']) - 200).' weitere Hinweise');
        }
        $this->line($commit ? '<info>Übernommen.</info> Ein erneuter Lauf aktualisiert dieselben Datensätze.' : '<comment>Trockenlauf: nichts geschrieben.</comment> Mit --commit übernehmen.');

        return self::SUCCESS;
    }
}
