<?php

namespace Modules\Customers\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;
use Modules\Customers\Services\CustomerDirectory;
use Tests\TestCase;

class SiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_site_becomes_primary_and_only_one_primary_exists(): void
    {
        $customer = Customer::factory()->create();
        $this->actingAs($this->technician());

        $a = $this->postJson("/api/v1/customers/{$customer->id}/sites", ['name' => 'Werk A'])->assertCreated()->assertJsonPath('data.is_primary', true);
        $b = $this->postJson("/api/v1/customers/{$customer->id}/sites", ['name' => 'Werk B', 'is_primary' => true])->assertCreated()->assertJsonPath('data.is_primary', true);

        $this->assertFalse(Site::find($a->json('data.id'))->is_primary);
        $this->assertSame(1, $customer->sites()->where('is_primary', true)->count());
        $this->assertSame($b->json('data.id'), $customer->primarySite->id);
    }

    public function test_site_names_are_unique_per_customer(): void
    {
        $customer = Customer::factory()->create();
        $other = Customer::factory()->create();
        $this->actingAs($this->technician());

        $this->postJson("/api/v1/customers/{$customer->id}/sites", ['name' => 'Werk A'])->assertCreated();
        $this->postJson("/api/v1/customers/{$customer->id}/sites", ['name' => 'Werk A'])->assertUnprocessable();
        $this->postJson("/api/v1/customers/{$other->id}/sites", ['name' => 'Werk A'])->assertCreated();
    }

    public function test_reader_cannot_manage_sites(): void
    {
        $customer = Customer::factory()->create();
        $reader = $this->reader();
        $reader->customers()->attach($customer);

        $this->actingAs($reader)->postJson("/api/v1/customers/{$customer->id}/sites", ['name' => 'X'])->assertForbidden();
        $this->getJson("/api/v1/customers/{$customer->id}/sites")->assertOk();
    }

    public function test_archived_customers_are_read_only(): void
    {
        $customer = Customer::factory()->create(['archived_at' => now()]);

        $this->actingAs($this->technician())->postJson("/api/v1/customers/{$customer->id}/sites", ['name' => 'X'])->assertForbidden();
    }

    public function test_editing_the_address_of_the_synced_site_detaches_it(): void
    {
        $customer = Customer::factory()->create(['city' => 'Alt']);
        $site = app(CustomerDirectory::class)->ensurePrimarySite($customer);
        $this->assertSame(Site::SOURCE_CUSTOMER_ADDRESS, $site->source);

        $this->actingAs($this->technician())->patchJson("/api/v1/sites/{$site->id}", ['notes' => 'Schlüssel beim Hausmeister'])->assertOk()
            ->assertJsonPath('data.source', Site::SOURCE_CUSTOMER_ADDRESS);
        $this->patchJson("/api/v1/sites/{$site->id}", ['street' => 'Neue Straße 2'])->assertOk()
            ->assertJsonPath('data.source', Site::SOURCE_MANUAL);

        // Kundenanschrift ändert sich → von Hand gepflegter Standort bleibt
        $customer->update(['city' => 'Neu']);
        app(CustomerDirectory::class)->ensurePrimarySite($customer);
        $this->assertSame('Alt', $site->fresh()->city);
    }

    public function test_synced_site_follows_customer_address(): void
    {
        $customer = Customer::factory()->create(['city' => 'Alt']);
        $site = app(CustomerDirectory::class)->ensurePrimarySite($customer);

        $customer->update(['city' => 'Neu', 'street' => 'Hauptstr. 1']);
        app(CustomerDirectory::class)->ensurePrimarySite($customer);

        $this->assertSame('Neu', $site->fresh()->city);
        $this->assertSame(1, $customer->sites()->count());
    }

    public function test_deleting_the_primary_site_promotes_another(): void
    {
        $customer = Customer::factory()->create();
        $this->actingAs($this->technician());
        $a = $this->postJson("/api/v1/customers/{$customer->id}/sites", ['name' => 'A'])->json('data.id');
        $b = $this->postJson("/api/v1/customers/{$customer->id}/sites", ['name' => 'B'])->json('data.id');

        $this->deleteJson("/api/v1/sites/{$a}")->assertNoContent();
        $this->assertTrue(Site::find($b)->is_primary);
    }

    public function test_validation_of_coordinates_and_country(): void
    {
        $customer = Customer::factory()->create();

        $this->actingAs($this->technician())->postJson("/api/v1/customers/{$customer->id}/sites", ['name' => 'X', 'lat' => 120, 'country' => 'DEU'])
            ->assertUnprocessable()->assertJsonValidationErrors(['lat', 'country']);
    }
}
