<?php

namespace Modules\Network\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Modules\Network\Models\Attachment;

/**
 * Entfernt Dateien ohne Datenbankzeile. Das passiert, wenn Geräte oder Orte per Kaskade verschwinden
 * (z. B. Standort gelöscht) oder ein Upload abbricht. Frische Dateien (< 1 Stunde) bleiben liegen.
 */
class PruneAttachmentsCommand extends Command
{
    protected $signature = 'attachments:prune {--dry-run : Nur anzeigen}';

    protected $description = 'Verwaiste Anhang-Dateien löschen';

    public function handle(): int
    {
        $diskName = config('network.attachments.disk');
        $disk = Storage::disk($diskName);
        $known = array_flip(Attachment::query()->where('disk', $diskName)->pluck('path')->all());
        $cutoff = now()->subHour()->getTimestamp();
        $removed = 0;

        foreach ($disk->allFiles(Attachment::DIRECTORY) as $path) {
            if (isset($known[$path]) || $disk->lastModified($path) > $cutoff) {
                continue;
            }
            $this->line(($this->option('dry-run') ? 'würde löschen: ' : 'lösche: ').$path);
            if (! $this->option('dry-run')) {
                $disk->delete($path);
            }
            $removed++;
        }
        $this->info("{$removed} verwaiste Datei(en).");

        return self::SUCCESS;
    }
}
