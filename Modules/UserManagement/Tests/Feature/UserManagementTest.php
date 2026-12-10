<?php

namespace Modules\UserManagement\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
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

    public function test_admin_creates_local_user_and_sets_password(): void
    {
        $admin = $this->admin();
        $customer = Customer::factory()->create();

        $id = $this->actingAs($admin)->postJson('/api/v1/users', [
            'username' => 'aushilfe', 'name' => 'Aushilfe', 'password' => 'kurz',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        $id = $this->actingAs($admin)->postJson('/api/v1/users', [
            'username' => 'aushilfe', 'name' => 'Aushilfe', 'email' => 'aushilfe@example.test', 'password' => 'Lang-genug-123',
            'customer_ids' => [$customer->id],
        ])->assertCreated()
            ->assertJsonPath('data.roles', [Permissions::ROLE_READER])
            ->assertJsonPath('data.is_ldap', false)
            ->json('data.id');

        $this->postJson('/login-spa', ['login' => 'aushilfe', 'password' => 'Lang-genug-123'])->assertOk();
        $this->actingAs($admin)->patchJson("/api/v1/users/{$id}", ['password' => 'Neues-Passwort-456', 'name' => 'Aushilfe Lager'])
            ->assertOk()->assertJsonPath('data.name', 'Aushilfe Lager');
        $this->assertTrue(Hash::check('Neues-Passwort-456', User::findOrFail($id)->password));
    }

    public function test_ldap_master_data_is_read_only_and_lock_revokes_tokens(): void
    {
        $admin = $this->admin();
        $user = $this->reader();
        $user->forceFill(['ldap_guid' => 'guid-1'])->save();
        $user->createToken('cli', ['read']);

        $this->actingAs($admin)->patchJson("/api/v1/users/{$user->id}", ['name' => 'Anders'])->assertUnprocessable();
        $this->actingAs($admin)->patchJson("/api/v1/users/{$user->id}", ['is_active' => false])->assertOk();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_custom_roles_can_be_managed_default_roles_not(): void
    {
        $admin = $this->admin();

        $catalog = $this->actingAs($admin)->getJson('/api/v1/roles')->assertOk()->json('meta.permissions');
        $this->assertSame(Permissions::ALL, $catalog);
        $this->actingAs($admin)->postJson('/api/v1/roles', ['name' => 'Azubi', 'permissions' => [Permissions::NETWORK_WRITE, 'gibt.es.nicht']])
            ->assertUnprocessable();
        $this->actingAs($admin)->postJson('/api/v1/roles', ['name' => 'Azubi', 'permissions' => [Permissions::NETWORK_WRITE]])
            ->assertCreated()->assertJsonPath('data.is_default', false);

        $user = $this->reader();
        $this->actingAs($admin)->patchJson("/api/v1/users/{$user->id}", ['roles' => ['Azubi']])->assertOk();
        $this->assertTrue($user->fresh()->can(Permissions::NETWORK_WRITE));

        $this->actingAs($admin)->putJson('/api/v1/roles/Azubi', ['name' => 'Auszubildende', 'permissions' => []])->assertOk();
        $this->assertFalse($user->fresh()->can(Permissions::NETWORK_WRITE));
        $this->actingAs($admin)->deleteJson('/api/v1/roles/Auszubildende')->assertUnprocessable();

        $this->actingAs($admin)->putJson('/api/v1/roles/'.Permissions::ROLE_READER, ['name' => Permissions::ROLE_READER, 'permissions' => [Permissions::USERS_MANAGE]])
            ->assertUnprocessable();
        $this->actingAs($admin)->deleteJson('/api/v1/roles/'.Permissions::ROLE_TECHNICIAN)->assertUnprocessable();
        $this->actingAs($this->technician())->postJson('/api/v1/roles', ['name' => 'X'])->assertForbidden();
    }

    public function test_own_preferences_and_password(): void
    {
        $user = $this->reader();

        $this->actingAs($user)->patchJson('/api/v1/me/preferences', ['theme' => 'neon'])->assertUnprocessable();
        $this->actingAs($user)->patchJson('/api/v1/me/preferences', ['timezone' => 'Mond/Basis'])->assertUnprocessable();
        $this->actingAs($user)->patchJson('/api/v1/me/preferences', ['columns' => ['devices' => ['name; drop']]])->assertUnprocessable();
        $this->actingAs($user)->patchJson('/api/v1/me/preferences', ['theme' => 'light', 'timezone' => 'Europe/Berlin', 'columns' => ['devices' => ['name', 'type']]])
            ->assertOk()->assertJsonPath('data.theme', 'light');
        // Spalten eigener Felder (#59)
        $this->actingAs($user)->patchJson('/api/v1/me/preferences', ['columns' => ['portview' => ['cf:kostenstelle', 'id']]])->assertOk();
        $this->actingAs($user)->patchJson('/api/v1/me/preferences', ['columns' => ['portview' => ['xx:kostenstelle']]])->assertUnprocessable();
        $this->actingAs($user)->patchJson('/api/v1/me/preferences', ['columns' => ['customers' => ['name']]])
            ->assertOk()->assertJsonPath('data.columns.devices', ['name', 'type'])->assertJsonPath('data.columns.customers', ['name']);
        $this->actingAs($user)->patchJson('/api/v1/me/preferences', ['columns' => ['devices' => null]])
            ->assertOk()->assertJsonMissingPath('data.columns.devices');
        $this->actingAs($user)->getJson('/api/user')->assertJsonPath('data.preferences.timezone', 'Europe/Berlin')
            ->assertJsonPath('data.preferences.expert', false);
        // Expertenmodus (#39)
        $this->actingAs($user)->patchJson('/api/v1/me/preferences', ['expert' => 'vielleicht'])->assertUnprocessable();
        $this->actingAs($user)->patchJson('/api/v1/me/preferences', ['expert' => true])->assertOk()
            ->assertJsonPath('data.expert', true)->assertJsonPath('data.theme', 'light');

        $user->forceFill(['password' => 'Altes-Passwort-1'])->save();
        $this->actingAs($user)->putJson('/api/v1/me/password', ['current_password' => 'falsch', 'password' => 'Neues-Passwort-1', 'password_confirmation' => 'Neues-Passwort-1'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->actingAs($user)->putJson('/api/v1/me/password', ['current_password' => 'Altes-Passwort-1', 'password' => 'Neues-Passwort-1', 'password_confirmation' => 'Neues-Passwort-1'])
            ->assertOk();
        $this->assertTrue(Hash::check('Neues-Passwort-1', $user->fresh()->password));

        $user->forceFill(['ldap_guid' => 'guid-2'])->save();
        $this->actingAs($user)->putJson('/api/v1/me/password', ['current_password' => 'Neues-Passwort-1', 'password' => 'Noch-eins-1234', 'password_confirmation' => 'Noch-eins-1234'])
            ->assertUnprocessable();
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
