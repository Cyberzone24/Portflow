<?php

namespace Modules\Customers\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Customers\Models\Customer;
use Tests\TestCase;

/** Mandantentrennung: Ohne „customers.view-all“ nur zugeordnete Kunden (Befund B-20) */
class CustomerAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_reader_sees_only_assigned_customers(): void
    {
        [$own, $foreign] = Customer::factory()->count(2)->create();
        $reader = $this->reader();
        $reader->customers()->attach($own);

        $this->actingAs($reader)->getJson('/api/v1/customers')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
        $this->getJson("/api/v1/customers/{$own->id}")->assertOk();
        $this->getJson("/api/v1/customers/{$foreign->id}")->assertForbidden();
        $this->getJson("/api/v1/customers/{$foreign->id}/sites")->assertForbidden();
    }

    public function test_technician_sees_all_customers(): void
    {
        Customer::factory()->count(3)->create();

        $this->actingAs($this->technician())->getJson('/api/v1/customers')->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_customer_is_addressable_by_uuid_or_number(): void
    {
        $customer = Customer::factory()->create(['customer_number' => '10012']);
        $this->actingAs($this->technician());

        $this->getJson('/api/v1/customers/10012')->assertOk()->assertJsonPath('data.id', $customer->id);
        $this->getJson("/api/v1/customers/{$customer->id}")->assertOk()->assertJsonPath('data.customer_number', '10012');
        $this->getJson('/api/v1/customers/99999')->assertNotFound();
    }

    public function test_search_and_archived_filter(): void
    {
        Customer::factory()->create(['name' => 'Muster GmbH', 'customer_number' => '10001']);
        Customer::factory()->create(['name' => 'Beispiel AG', 'customer_number' => '10002', 'city' => 'Musterstadt']);
        Customer::factory()->create(['name' => 'Alt KG', 'archived_at' => now()]);
        $this->actingAs($this->technician());

        $this->getJson('/api/v1/customers?search=muster')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/customers?search=10002')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/customers')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/customers?include_archived=1')->assertJsonCount(3, 'data');
    }

    public function test_local_customers_only_without_cybertools(): void
    {
        $admin = $this->admin();
        $payload = ['name' => 'Lokal GmbH', 'customer_number' => '20001', 'street' => 'Weg 1', 'zip_code' => '12345', 'city' => 'Ort', 'country' => 'DE'];

        $this->actingAs($admin)->postJson('/api/v1/customers', $payload)->assertCreated()
            ->assertJsonPath('data.source', Customer::SOURCE_LOCAL)
            ->assertJsonPath('data.sites.0.name', 'Hauptstandort Ort')
            ->assertJsonPath('data.sites.0.is_primary', true);

        config(['cybertools.enabled' => true]);
        $this->postJson('/api/v1/customers', ['name' => 'Noch einer'])->assertForbidden();

        // ausdrücklich erlaubt
        config(['portflow.allow_local_customers' => 'true']);
        $this->postJson('/api/v1/customers', ['name' => 'Noch einer'])->assertCreated();
    }

    public function test_technician_cannot_create_customers(): void
    {
        $this->actingAs($this->technician())->postJson('/api/v1/customers', ['name' => 'X'])->assertForbidden();
    }

    public function test_cybertools_customers_are_read_only(): void
    {
        $customer = Customer::factory()->fromCybertools()->create();

        $this->actingAs($this->admin())->patchJson("/api/v1/customers/{$customer->id}", ['name' => 'Neu'])->assertUnprocessable();
    }

    public function test_local_customer_update_and_archive(): void
    {
        $customer = Customer::factory()->create();
        $this->actingAs($this->admin());

        $this->patchJson("/api/v1/customers/{$customer->id}", ['name' => 'Neuer Name', 'archived' => true])->assertOk()
            ->assertJsonPath('data.name', 'Neuer Name');
        $this->assertNotNull($customer->fresh()->archived_at);

        $this->patchJson("/api/v1/customers/{$customer->id}", ['archived' => false])->assertOk();
        $this->assertNull($customer->fresh()->archived_at);
    }

    public function test_changes_are_logged_with_user(): void
    {
        $admin = $this->admin();
        $customer = Customer::factory()->create();
        $this->actingAs($admin)->patchJson("/api/v1/customers/{$customer->id}", ['name' => 'Geändert'])->assertOk();

        $this->assertDatabaseHas('activity_log', [
            'subject_id' => $customer->id, 'event' => 'updated', 'causer_id' => $admin->id,
        ]);
    }
}
