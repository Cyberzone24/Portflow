<?php

namespace Modules\UserManagement\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Customers\Models\Customer;
use Tests\TestCase;

class ApiTokenTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_creates_lists_and_revokes_own_tokens(): void
    {
        $user = $this->technician();

        $response = $this->actingAs($user)->postJson('/api/v1/tokens', ['name' => 'CLI Laptop', 'abilities' => ['read', 'write']])
            ->assertCreated()->assertJsonStructure(['id', 'token']);
        $this->assertStringContainsString('|', $response->json('token'));

        $this->getJson('/api/v1/tokens')->assertOk()->assertJsonPath('data.0.name', 'CLI Laptop')->assertJsonMissingPath('data.0.token');

        $this->deleteJson('/api/v1/tokens/'.$response->json('id'))->assertNoContent();
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_unknown_abilities_are_rejected(): void
    {
        $this->actingAs($this->technician())->postJson('/api/v1/tokens', ['name' => 'x', 'abilities' => ['*']])->assertUnprocessable();
    }

    public function test_read_token_can_read_but_not_write(): void
    {
        $user = $this->technician();
        $token = $user->createToken('cli', ['read'])->plainTextToken;
        $customer = Customer::factory()->create();

        $this->withToken($token)->getJson('/api/v1/customers')->assertOk();
        $this->withToken($token)->postJson("/api/v1/customers/{$customer->id}/sites", ['name' => 'Halle'])->assertForbidden();
    }

    public function test_write_token_can_write(): void
    {
        $user = $this->technician();
        $token = $user->createToken('cli', ['read', 'write'])->plainTextToken;
        $customer = Customer::factory()->create();

        $this->withToken($token)->postJson("/api/v1/customers/{$customer->id}/sites", ['name' => 'Halle'])->assertCreated();
    }

    public function test_tokens_cannot_create_further_tokens(): void
    {
        $token = $this->technician()->createToken('cli', ['read', 'write'])->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/tokens', ['name' => 'x', 'abilities' => ['read']])->assertForbidden();
    }

    public function test_token_of_locked_user_is_rejected(): void
    {
        $user = $this->technician();
        $token = $user->createToken('cli', ['read'])->plainTextToken;
        $user->update(['is_active' => false]);

        $this->withToken($token)->getJson('/api/v1/customers')->assertUnauthorized();
    }
}
