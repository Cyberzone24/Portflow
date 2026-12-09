<?php

namespace Modules\Network\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Attachment;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Tests\NetworkFixtures;
use Tests\TestCase;

class AttachmentTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->buildNetwork();
    }

    private function png(int $w = 4, int $h = 3): UploadedFile
    {
        // Kleines, gültiges PNG ohne GD: 1 Pixel-Daten reichen für getimagesize
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $png = substr_replace($png, pack('N', $w).pack('N', $h), 16, 8);

        return UploadedFile::fake()->createWithContent('Rack Front.png', $png);
    }

    public function test_upload_list_preview_and_download_with_permissions(): void
    {
        $tech = $this->technician();
        $id = $this->actingAs($tech)->post("/api/v1/devices/{$this->switch->id}/attachments", ['file' => $this->png(), 'description' => 'Front'], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Rack Front.png')->assertJsonPath('data.mime', 'image/png')
            ->assertJsonPath('data.image', true)->assertJsonPath('data.width', 4)->assertJsonPath('data.height', 3)
            ->json('data.id');
        $attachment = Attachment::find($id);
        Storage::disk('local')->assertExists($attachment->path);
        $this->assertStringStartsWith("attachments/{$this->customer->id}/", $attachment->path);
        $this->assertSame('attachment_added', JournalEntry::query()->where('subject_id', $this->switch->id)->value('action'));

        $this->getJson("/api/v1/devices/{$this->switch->id}/attachments")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.can_edit', true)->assertJsonPath('data.0.uploaded_by', $tech->name);

        $inline = $this->get("/api/v1/attachments/{$id}/file")->assertOk();
        $this->assertSame('image/png', $inline->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', $inline->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $inline->headers->get('X-Content-Type-Options'));
        $download = $this->get("/api/v1/attachments/{$id}/file?download=1")->assertOk();
        $this->assertStringStartsWith('attachment', $download->headers->get('Content-Disposition'));

        // Leser ohne Kundenzugriff sieht nichts, mit Zugriff nur lesend
        $reader = $this->reader();
        $this->actingAs($reader)->get("/api/v1/attachments/{$id}/file")->assertForbidden();
        $this->getJson("/api/v1/devices/{$this->switch->id}/attachments")->assertForbidden();
        $reader->customers()->attach($this->customer);
        $this->get("/api/v1/attachments/{$id}/file")->assertOk();
        $this->getJson("/api/v1/devices/{$this->switch->id}/attachments")->assertOk()->assertJsonPath('meta.can_edit', false);
        $this->post("/api/v1/devices/{$this->switch->id}/attachments", ['file' => $this->png()], ['Accept' => 'application/json'])->assertForbidden();
        $this->patchJson("/api/v1/attachments/{$id}", ['description' => 'x'])->assertForbidden();
        $this->deleteJson("/api/v1/attachments/{$id}")->assertForbidden();

        // Archivierter Kunde: lesen ja, ändern nein
        $this->customer->update(['archived_at' => now()]);
        $this->actingAs($tech)->get("/api/v1/attachments/{$id}/file")->assertOk();
        $this->deleteJson("/api/v1/attachments/{$id}")->assertForbidden();
    }

    public function test_dangerous_types_are_rejected_and_unknown_types_only_downloaded(): void
    {
        $this->actingAs($this->technician());
        $url = "/api/v1/locations/{$this->rack->id}/attachments";
        foreach (['bild.svg', 'seite.html', 'tool.exe', 'skript.php'] as $name) {
            $this->post($url, ['file' => UploadedFile::fake()->createWithContent($name, '<svg onload="alert(1)"/>')], ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('file');
        }

        // HTML-Inhalt hinter .txt wird als Download und nie als HTML ausgeliefert
        $id = $this->post($url, ['file' => UploadedFile::fake()->createWithContent('../../notiz.txt', '<html><script>alert(1)</script></html>')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.name', 'notiz.txt')->assertJsonPath('data.inline', false)->json('data.id');
        $response = $this->get("/api/v1/attachments/{$id}/file")->assertOk();
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', $response->headers->get('Content-Disposition'));

        // Zu groß
        config(['network.attachments.max_kb' => 1]);
        $this->post($url, ['file' => UploadedFile::fake()->create('gross.pdf', 5)], ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_rename_keeps_extension_and_delete_removes_file(): void
    {
        $this->actingAs($this->technician());
        $data = $this->post("/api/v1/locations/{$this->room->id}/attachments", ['file' => UploadedFile::fake()->createWithContent('plan.pdf', '%PDF-1.4 test')], ['Accept' => 'application/json'])
            ->assertCreated()->json('data');
        $this->assertSame('application/pdf', $data['mime']);
        $this->assertTrue($data['inline']);
        $this->assertFalse($data['image']);

        $this->patchJson("/api/v1/attachments/{$data['id']}", ['name' => 'Grundriss 1. OG', 'description' => 'Stand 2026'])->assertOk()
            ->assertJsonPath('data.name', 'Grundriss 1. OG.pdf')->assertJsonPath('data.description', 'Stand 2026');

        $path = Attachment::find($data['id'])->path;
        $this->deleteJson("/api/v1/attachments/{$data['id']}")->assertNoContent();
        Storage::disk('local')->assertMissing($path);
        $this->assertDatabaseCount('attachments', 0);
    }

    public function test_device_delete_and_prune_remove_files(): void
    {
        $this->actingAs($this->technician());
        $a = Attachment::find($this->post("/api/v1/devices/{$this->patchpanel->id}/attachments", ['file' => $this->png()], ['Accept' => 'application/json'])->json('data.id'));
        $this->deleteJson("/api/v1/devices/{$this->patchpanel->id}")->assertNoContent();
        Storage::disk('local')->assertMissing($a->path);

        // Kaskade über die Datenbank (Standort gelöscht) lässt die Datei zurück → prune
        $b = Attachment::find($this->post("/api/v1/devices/{$this->switch->id}/attachments", ['file' => $this->png()], ['Accept' => 'application/json'])->json('data.id'));
        $keep = Attachment::find($this->post("/api/v1/locations/{$this->room->id}/attachments", ['file' => $this->png()], ['Accept' => 'application/json'])->json('data.id'));
        Attachment::query()->whereKey($b->id)->delete();   // ohne Modell-Ereignis
        $this->travel(2)->hours();
        $this->artisan('attachments:prune')->assertSuccessful();
        Storage::disk('local')->assertMissing($b->path);
        Storage::disk('local')->assertExists($keep->path);
    }

    public function test_other_customers_cannot_reach_attachments(): void
    {
        $this->actingAs($this->technician());
        $id = $this->post("/api/v1/devices/{$this->switch->id}/attachments", ['file' => $this->png()], ['Accept' => 'application/json'])->json('data.id');

        $other = Customer::factory()->create();
        $reader = $this->reader();
        $reader->customers()->attach($other);
        $this->actingAs($reader)->get("/api/v1/attachments/{$id}/file")->assertForbidden();
    }

    public function test_guest_gets_401_instead_of_login_redirect(): void
    {
        // Browser ohne Sitzung (z. B. Link aus Lesezeichen): kein 500 wegen fehlender Login-Route
        $this->get('/api/v1/attachments/00000000-0000-0000-0000-000000000000/file')->assertUnauthorized();
    }
}
