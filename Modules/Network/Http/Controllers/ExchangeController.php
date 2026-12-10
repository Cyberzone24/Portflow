<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Modules\Customers\Models\Customer;
use Modules\Network\Services\Exchange\Csv;
use Modules\Network\Services\Exchange\Exporter;
use Modules\Network\Services\Exchange\Importer;
use Modules\Network\Services\Exchange\Schema;
use Symfony\Component\HttpFoundation\Response;

/** Import und Export der Netzwerkdoku je Kunde (CSV je Bereich, JSON gesamt) */
class ExchangeController extends Controller
{
    public function schema(): array
    {
        return ['data' => Schema::describe(), 'meta' => ['format' => Schema::FORMAT, 'version' => Schema::VERSION, 'max_rows' => Importer::MAX_ROWS]];
    }

    public function export(Request $request, Customer $customer): Response
    {
        $this->authorize('view', $customer);
        $data = $request->validate([
            'format' => ['sometimes', Rule::in(['json', 'csv'])],
            'entity' => ['required_if:format,csv', Rule::in(array_keys(Schema::ENTITIES))],
        ]);
        $exporter = new Exporter($customer);
        $base = 'portflow-'.Str::slug($customer->customer_number ?: $customer->name).'-'.now()->format('Ymd');

        if (($data['format'] ?? 'json') === 'csv') {
            return response(Csv::write(Schema::columns($data['entity'], $customer->id), $exporter->rows($data['entity'])), 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"{$base}-{$data['entity']}.csv\"",
            ]);
        }

        return response()->json($exporter->document(), 200, [
            'Content-Disposition' => "attachment; filename=\"{$base}.json\"",
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Vorschau (apply=0) oder Übernahme (apply=1). Bei Fehlern wird nichts gespeichert. */
    public function import(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('editNetwork', $customer);
        $request->validate([
            'file' => ['required_without:content', 'file', 'max:10240'],
            'content' => ['required_without:file', 'string', 'max:10485760'],
            'entity' => ['nullable', Rule::in(array_keys(Schema::ENTITIES))],
            'apply' => ['sometimes', 'boolean'],
        ]);
        $content = $request->hasFile('file') ? (string) file_get_contents($request->file('file')->getRealPath()) : (string) $request->input('content');

        try {
            $sections = $this->sections($content, $request->input('entity'));
            $result = (new Importer($customer))->run($sections, $request->boolean('apply'));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($result['applied']) {
            activity('network')->causedBy($request->user())->performedOn($customer)->event('import')
                ->withProperties(['summary' => $result['summary']])->log(__('Import der Netzwerkdoku'));
        }

        return response()->json(['data' => $result], $request->boolean('apply') && ! $result['applied'] ? 422 : 200);
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function sections(string $content, ?string $entity): array
    {
        $trimmed = ltrim(preg_replace('/^\x{FEFF}/u', '', $content));
        if ($trimmed === '') {
            throw new InvalidArgumentException(__('Die Datei ist leer.'));
        }
        if (! str_starts_with($trimmed, '{') && ! str_starts_with($trimmed, '[')) {
            if (! $entity) {
                throw new InvalidArgumentException(__('Für CSV bitte den Bereich wählen (z. B. Geräte).'));
            }

            return [$entity => Csv::read($content)];
        }

        $json = json_decode($trimmed, true);
        if (! is_array($json)) {
            throw new InvalidArgumentException(__('Ungültiges JSON: :message', ['message' => json_last_error_msg()]));
        }
        if (array_is_list($json)) {
            if (! $entity) {
                throw new InvalidArgumentException(__('Für eine JSON-Liste bitte den Bereich wählen.'));
            }
            $json = [$entity => $json];
        } elseif (($json['format'] ?? Schema::FORMAT) !== Schema::FORMAT) {
            throw new InvalidArgumentException(__('Unbekanntes Format „:format“.', ['format' => $json['format']]));
        }

        $sections = [];
        foreach (array_keys(Schema::ENTITIES) as $name) {
            if ($entity && $name !== $entity) {
                continue;
            }
            if (! isset($json[$name])) {
                continue;
            }
            if (! is_array($json[$name]) || ! array_is_list($json[$name])) {
                throw new InvalidArgumentException(__('„:name“ muss eine Liste sein.', ['name' => $name]));
            }
            foreach ($json[$name] as $i => $row) {
                if (! is_array($row) || array_is_list($row)) {
                    throw new InvalidArgumentException("{$name}, Eintrag ".($i + 1).': Objekt erwartet.');
                }
                $sections[$name][$i + 1] = $row;
            }
        }
        if (! $sections) {
            throw new InvalidArgumentException(__('Keine importierbaren Bereiche gefunden.'));
        }

        return $sections;
    }
}
