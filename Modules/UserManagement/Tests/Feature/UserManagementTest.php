<?php

namespace Modules\UserManagement\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Customers\Models\Customer;
use Modules\UserManagement\Support\Permissions;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admins_manage_users(): void
    {
        $this->actingAs($this->technician())->getJson('/api/v1/users')->assertForbidden();
        $this->actingAs($this->admin())->getJson('/api/v1/users')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_admin_assigns_roles_customers_and_emergency_login(): void
    {
        $admin = $this->admin();
        $user = $this->reader();
        $customers = Customer::factory()->count(2)->create();

        $this->actingAs($admin)->patchJson("/api/v1/users/{$user->id}", [
            'roles' => [Permissions::ROLE_TECHNICIAN],
            'customer_ids' => [$customers[0]->id],
            'is_local_login_allowed' => true,
        ])->assertOk()
            ->assertJsonPath('data.roles', [Permissions::ROLE_TECHNICIAN])
            ->assertJsonPath('data.customers.0.id', $customers[0]->id)
            ->assertJsonPath('data.is_local_login_allowed', true);
    }

    public function test_admin_cannot_lock_or_demote_self(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->patchJson("/api/v1/users/{$admin->id}", ['is_active' => false])->assertUnprocessable();
        $this->actingAs($admin)->patchJson("/api/v1/users/{$admin->id}", ['roles' => [Permissions::ROLE_READER]])->assertUnprocessable();
        $this->assertTrue($admin->fresh()->hasRole(Permissions::ROLE_ADMIN));
    }

    public function test_roles_endpoint_lists_permissions(): void
    {
        $this->actingAs($this->admin())->getJson('/api/v1/roles')->assertOk()
            ->assertJsonFragment(['name' => Permissions::ROLE_TECHNICIAN, 'permissions' => Permissions::ROLES[Permissions::ROLE_TECHNICIAN]]);
    }

    public function test_create_admin_command_without_mail(): void
    {
        $this->artisan('portflow:create-admin', ['username' => 'admin-notfall', '--password' => 'Sehr-Geheim-123'])->assertSuccessful();
        $user = User::query()->where('username', 'admin-notfall')->firstOrFail();
        $this->assertTrue($user->hasRole(Permissions::ROLE_ADMIN));
        $this->assertNull($user->ldap_guid);

        $this->postJson('/login-spa', ['login' => 'admin-notfall', 'password' => 'Sehr-Geheim-123'])->assertOk();
    }

    public function test_create_admin_rejects_short_password_and_ldap_accounts(): void
    {
        $this->artisan('portflow:create-admin', ['username' => 'admin', '--password' => 'kurz'])->assertFailed();
        User::factory()->ldap()->create(['username' => 'mmuster']);
        $this->artisan('portflow:create-admin', ['username' => 'mmuster', '--password' => 'Sehr-Geheim-123'])->assertFailed();
    }
}
