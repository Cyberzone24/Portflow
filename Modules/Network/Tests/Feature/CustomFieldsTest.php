<?php

namespace Modules\Network\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\CustomField;
use Modules\Network\Models\Device;
use Modules\Network\Services\Exchange\Csv;
use Modules\Network\Tests\NetworkFixtures;
use Tests\TestCase;

class CustomFieldsTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNetwork();
    }

    private function field(array $data): array
    {
        return $this->postJson('/api/v1/custom-fields', $data)->assertCreated()->json('data');
    }

    public function test_definitions_global_and_per_customer_with_permissions(): void
    {
        $this->actingAs($this->admin());
        $global = $this->field(['entity' => 'device', 'key' => 'inventarnummer', 'label' => 'Inventarnummer', 'type' => 'text', 'show_in_list' => true]);
        $this->assertSame('global', $global['scope']);
        $this->field(['customer_id' => $this->customer->id, 'entity' => 'device', 'key' => 'wartung_bis', 'label' => 'Wartung bis', 'type' => 'date']);

        // Schlüssel je Objektart eindeutig (global ↔ Kunde), Auswahl braucht Werte
        $this->postJson('/api/v1/custom-fields', ['customer_id' => $this->customer->id, 'entity' => 'device', 'key' => 'inventarnummer', 'label' => 'X', 'type' => 'text'])
            ->assertUnprocessable()->assertJsonValidationErrors('key');
        $this->postJson('/api/v1/custom-fields', ['entity' => 'device', 'key' => 'Gross', 'label' => 'X', 'type' => 'text'])->assertJsonValidationErrors('key');
        $this->postJson('/api/v1/custom-fields', ['entity' => 'port', 'key' => 'farbe', 'label' => 'Farbe', 'type' => 'select'])->assertJsonValidationErrors('options');

        // Anderer Kunde sieht nur das globale Feld
        $other = Customer::factory()->create();
        $tech = $this->technician();
        $this->actingAs($tech);
        $this->getJson("/api/v1/custom-fields?customer_id={$this->customer->id}&entity=device")->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('can.manage_customer', true);
        $this->getJson("/api/v1/custom-fields?customer_id={$other->id}")->assertJsonCount(1, 'data');

        // Leser darf nichts anlegen, Typ/Schlüssel sind nach dem Anlegen fest
        $reader = $this->reader();
        $reader->customers()->attach($this->customer);
        $this->actingAs($reader);
        $this->postJson('/api/v1/custom-fields', ['customer_id' => $this->customer->id, 'entity' => 'device', 'key' => 'x', 'label' => 'X', 'type' => 'text'])->assertForbidden();
        $this->actingAs($tech);
        $this->patchJson("/api/v1/custom-fields/{$global['id']}", ['type' => 'number'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->patchJson("/api/v1/custom-fields/{$global['id']}", ['label' => 'Inventar-Nr.'])->assertOk()->assertJsonPath('data.label', 'Inventar-Nr.');
    }

    public function test_values_are_validated_merged_and_searchable(): void
    {
        $this->actingAs($this->admin());
        $this->field(['entity' => 'device', 'key' => 'inventarnummer', 'label' => 'Inventarnummer', 'type' => 'text', 'required' => true]);
        $this->field(['entity' => 'device', 'key' => 'wartung_bis', 'label' => 'Wartung bis', 'type' => 'date']);
        $this->field(['entity' => 'device', 'key' => 'leistung', 'label' => 'Leistung', 'type' => 'number']);
        $this->field(['entity' => 'device', 'key' => 'mietgeraet', 'label' => 'Mietgerät', 'type' => 'bool']);
        $this->field(['entity' => 'device', 'key' => 'zustand', 'label' => 'Zustand', 'type' => 'select', 'options' => ['neu', 'gebraucht']]);
        $base = "/api/v1/customers/{$this->customer->id}/devices";

        // Pflichtfeld fehlt beim Anlegen, Typen falsch, Schlüssel unbekannt
        $this->postJson($base, ['name' => 'SW-NEU', 'type' => 'switch'])->assertUnprocessable()->assertJsonValidationErrors('custom.inventarnummer');
        $this->postJson($base, ['name' => 'SW-NEU', 'type' => 'switch', 'custom' => [
            'inventarnummer' => 'INV-1', 'wartung_bis' => '2027-02-30', 'leistung' => 'viel', 'zustand' => 'kaputt', 'gibtsnicht' => 1,
        ]])->assertUnprocessable()->assertJsonValidationErrors(['custom', 'custom.wartung_bis', 'custom.leistung', 'custom.zustand']);

        $id = $this->postJson($base, ['name' => 'SW-NEU', 'type' => 'switch', 'custom' => [
            'inventarnummer' => ' INV-Müller-7 ', 'wartung_bis' => '2027-03-31', 'leistung' => '12,5', 'mietgeraet' => 'ja', 'zustand' => 'neu',
        ]])->assertCreated()->assertJsonPath('data.custom.inventarnummer', 'INV-Müller-7')
            ->assertJsonPath('data.custom.leistung', 12.5)->assertJsonPath('data.custom.mietgeraet', true)->json('data.id');

        // Änderung: nur mitgeschickte Felder, leer entfernt den Wert; Pflichtfeld darf beim Ändern fehlen, aber nicht geleert werden
        $this->patchJson("/api/v1/devices/{$id}", ['custom' => ['leistung' => null, 'zustand' => 'gebraucht']])->assertOk()
            ->assertJsonPath('data.custom', ['inventarnummer' => 'INV-Müller-7', 'mietgeraet' => true, 'wartung_bis' => '2027-03-31', 'zustand' => 'gebraucht']);
        $this->patchJson("/api/v1/devices/{$id}", ['custom' => ['inventarnummer' => '']])->assertJsonValidationErrors('custom.inventarnummer');
        $this->patchJson("/api/v1/devices/{$id}", ['description' => 'x'])->assertOk();

        // Suche findet Werte (auch mit Umlaut) in Liste und globaler Suche
        $this->getJson("{$base}?search=müller")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/v1/search?q=INV-Müller')->assertOk()->assertJsonFragment(['id' => $id]);
    }

    public function test_ports_and_connections_and_delete_purges_values(): void
    {
        $this->actingAs($this->admin());
        $portField = $this->field(['customer_id' => $this->customer->id, 'entity' => 'port', 'key' => 'dosen_nr', 'label' => 'Dosen-Nr.', 'type' => 'text']);
        $this->field(['entity' => 'connection', 'key' => 'ticket', 'label' => 'Ticket', 'type' => 'url']);
        $this->field(['entity' => 'location', 'key' => 'schluessel', 'label' => 'Schlüssel', 'type' => 'text']);
        $port = $this->port($this->switch, 'Port 1');
        $pp = $this->port($this->patchpanel, '1.4/G.15');

        $this->patchJson("/api/v1/ports/{$port->id}", ['custom' => ['dosen_nr' => 'D-104']])->assertOk()->assertJsonPath('data.custom.dosen_nr', 'D-104');
        $this->patchJson("/api/v1/locations/{$this->room->id}", ['custom' => ['schluessel' => 'Generalschlüssel']])->assertOk()
            ->assertJsonPath('data.custom.schluessel', 'Generalschlüssel');
        $this->postJson("/api/v1/customers/{$this->customer->id}/connections", ['port_a_id' => $port->id, 'port_b_id' => $pp->id, 'custom' => ['ticket' => 'ftp://x']])
            ->assertJsonValidationErrors('custom.ticket');
        $this->postJson("/api/v1/customers/{$this->customer->id}/connections", ['port_a_id' => $port->id, 'port_b_id' => $pp->id, 'custom' => ['ticket' => 'https://tickets.example/42']])
            ->assertCreated()->assertJsonPath('data.custom.ticket', 'https://tickets.example/42');

        $this->deleteJson("/api/v1/custom-fields/{$portField['id']}")->assertNoContent();
        $this->assertNull($port->fresh()->custom);
        $this->assertSame(['schluessel' => 'Generalschlüssel'], $this->room->fresh()->custom);
        $this->assertSame(2, CustomField::count());
    }

    public function test_export_and_import_custom_columns(): void
    {
        $this->actingAs($this->admin());
        $this->field(['entity' => 'device', 'key' => 'inventarnummer', 'label' => 'Inventarnummer', 'type' => 'text']);
        $this->field(['entity' => 'device', 'key' => 'mietgeraet', 'label' => 'Mietgerät', 'type' => 'bool']);
        $this->switch->update(['custom' => ['inventarnummer' => 'INV-1', 'mietgeraet' => true]]);

        $rows = collect(Csv::read($this->get("/api/v1/customers/{$this->customer->id}/export?format=csv&entity=devices")->getContent()));
        $sw = $rows->firstWhere('name', 'SW-CORE-01');
        $this->assertSame(['INV-1', 'ja'], [$sw['custom.inventarnummer'], $sw['custom.mietgeraet']]);
        $this->assertArrayHasKey('custom.inventarnummer', $rows->firstWhere('name', 'PP-A1'));

        $url = "/api/v1/customers/{$this->customer->id}/import";
        $bad = "name;type;custom.mietgeraet;custom.farbe\nSW-CORE-01;switch;vielleicht;rot\n";
        $this->postJson($url, ['content' => $bad, 'entity' => 'devices', 'apply' => 1])->assertUnprocessable();

        $csv = "name;type;custom.inventarnummer;custom.mietgeraet\nSW-CORE-01;switch;INV-2;\nSW-NEU;switch;INV-3;nein\n";
        $result = $this->postJson($url, ['content' => $csv, 'entity' => 'devices', 'apply' => 1])->assertOk()->json('data');
        $this->assertContains('custom', collect($result['rows'])->firstWhere('line', 2)['changes']);
        $this->assertSame(['inventarnummer' => 'INV-2'], $this->switch->fresh()->custom);
        $this->assertSame(['inventarnummer' => 'INV-3', 'mietgeraet' => false], Device::query()->where('name', 'SW-NEU')->sole()->custom);

        $invalid = "name;type;custom.mietgeraet\nSW-CORE-01;switch;vielleicht\n";
        $rows = $this->postJson($url, ['content' => $invalid, 'entity' => 'devices', 'apply' => 1])->assertUnprocessable()->json('data.rows');
        $this->assertStringContainsString('Mietgerät', $rows[0]['errors'][0]);
    }
}
