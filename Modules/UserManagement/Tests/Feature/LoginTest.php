<?php

namespace Modules\UserManagement\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LdapRecord\Models\Model as LdapModel;
use Mockery;
use Modules\UserManagement\Ldap\Employee;
use Modules\UserManagement\Services\LdapDirectory;
use Modules\UserManagement\Support\Permissions;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    private array $groups = [];

    private function login(string $login, string $password)
    {
        return $this->postJson('/login-spa', ['login' => $login, 'password' => $password]);
    }

    public function test_local_user_logs_in_and_sees_roles_and_permissions(): void
    {
        $this->admin(['username' => 'admin', 'password' => 'Geheim-1234!']);

        $this->login('admin', 'Geheim-1234!')->assertOk()
            ->assertJsonPath('user.username', 'admin')
            ->assertJsonPath('user.roles.0', Permissions::ROLE_ADMIN);
        $this->assertAuthenticated();
        $this->getJson('/api/user')->assertOk()->assertJsonFragment(['permissions' => collect(Permissions::ROLES[Permissions::ROLE_ADMIN])->sort()->values()->all()]);
    }

    public function test_login_by_email_works(): void
    {
        $this->reader(['username' => 'max', 'email' => 'max@example.de', 'password' => 'Geheim-1234!']);

        $this->login('max@example.de', 'Geheim-1234!')->assertOk();
    }

    public function test_wrong_password_and_inactive_users_are_rejected(): void
    {
        $this->reader(['username' => 'max', 'password' => 'Geheim-1234!']);
        $this->reader(['username' => 'gesperrt', 'password' => 'Geheim-1234!', 'is_active' => false]);

        $this->login('max', 'falsch')->assertUnauthorized();
        $this->login('gesperrt', 'Geheim-1234!')->assertUnauthorized();
        $this->login('unbekannt', 'Geheim-1234!')->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_too_many_attempts_are_throttled(): void
    {
        $this->reader(['username' => 'max', 'password' => 'Geheim-1234!']);
        for ($i = 0; $i < 5; $i++) {
            $this->login('max', 'falsch')->assertUnauthorized();
        }

        // auch das richtige Passwort wird jetzt abgewiesen
        $this->login('max', 'Geheim-1234!')->assertStatus(429);
    }

    public function test_locked_user_loses_access_immediately(): void
    {
        $user = $this->reader();
        $this->actingAs($user)->getJson('/api/user')->assertOk();

        $user->update(['is_active' => false]);
        $this->actingAs($user->fresh())->getJson('/api/user')->assertUnauthorized();
    }

    public function test_logout(): void
    {
        $this->reader(['username' => 'max', 'password' => 'Geheim-1234!']);
        $this->login('max', 'Geheim-1234!')->assertOk();

        $this->postJson('/logout-spa')->assertOk();
        $this->assertGuest('web');
    }

    // --- FreeIPA --------------------------------------------------------------------------------------

    private function ldapEntry(string $uid = 'mmuster', string $guid = 'guid-1', bool $locked = false): LdapModel
    {
        return (new Employee)->setRawAttributes(array_filter([
            'ipauniqueid' => [$guid], 'uid' => [$uid], 'cn' => ['Max Muster'], 'mail' => ["{$uid}@cyberzone.example"],
            'nsaccountlock' => $locked ? ['TRUE'] : null,
        ]));
    }

    /** FreeIPA ersetzen: Bind gelingt nur mit $password, Gruppen wie angegeben */
    private function fakeDirectory(?LdapModel $entry, string $password = 'ldap-pass', array $groups = []): void
    {
        config(['usermanagement.ldap.enabled' => true]);
        $directory = Mockery::mock(LdapDirectory::class);
        $directory->shouldReceive('findByLogin')->andReturn($entry);
        $directory->shouldReceive('findByGuid')->andReturn($entry);
        $directory->shouldReceive('findByUsername')->andReturn($entry);
        $directory->shouldReceive('bind')->andReturnUsing(fn ($e, $p) => $p === $password);
        $this->groups = $groups;
        // Gruppen über die Eigenschaft: Laravel hält den Controller (und damit den Dienst) zwischen Anfragen im Test
        $directory->shouldReceive('groupNames')->andReturnUsing(fn () => $this->groups);
        $this->app->instance(LdapDirectory::class, $directory);
    }

    public function test_first_ldap_login_imports_user_with_default_role(): void
    {
        $this->fakeDirectory($this->ldapEntry());

        $this->login('mmuster', 'ldap-pass')->assertOk()->assertJsonPath('user.is_ldap', true);

        $user = User::query()->where('username', 'mmuster')->firstOrFail();
        $this->assertSame('guid-1', $user->ldap_guid);
        $this->assertSame('Max Muster', $user->name);
        $this->assertTrue($user->hasRole(Permissions::ROLE_READER));
        $this->assertFalse($user->is_local_login_allowed);
    }

    public function test_ldap_password_is_checked_by_bind_not_locally(): void
    {
        $this->fakeDirectory($this->ldapEntry());
        $this->login('mmuster', 'ldap-pass')->assertOk();
        $this->postJson('/logout-spa');

        $this->login('mmuster', 'falsch')->assertUnauthorized();
    }

    public function test_group_mapping_grants_and_revokes_managed_roles_only(): void
    {
        config(['usermanagement.ldap_roles' => [
            'groups' => ['portflow-admins' => [Permissions::ROLE_ADMIN]],
            'default_roles' => [Permissions::ROLE_READER],
        ]]);
        $this->fakeDirectory($this->ldapEntry(), groups: ['portflow-admins']);
        $this->login('mmuster', 'ldap-pass')->assertOk();
        $user = User::query()->where('username', 'mmuster')->firstOrFail();
        $this->assertTrue($user->hasRole(Permissions::ROLE_ADMIN));
        $user->assignRole(Permissions::ROLE_TECHNICIAN); // von Hand vergeben
        $this->postJson('/logout-spa');

        // aus der Gruppe entfernt → Admin weg, Techniker bleibt
        $this->groups = ['ipausers'];
        $this->login('mmuster', 'ldap-pass')->assertOk();
        $user = $user->fresh();
        $this->assertFalse($user->hasRole(Permissions::ROLE_ADMIN));
        $this->assertTrue($user->hasRole(Permissions::ROLE_TECHNICIAN));
    }

    public function test_account_locked_in_freeipa_cannot_log_in(): void
    {
        $this->fakeDirectory($this->ldapEntry(locked: true));

        $this->login('mmuster', 'ldap-pass')->assertUnauthorized();
        $this->assertFalse(User::query()->where('username', 'mmuster')->firstOrFail()->is_active);
    }

    public function test_service_accounts_are_excluded(): void
    {
        $this->fakeDirectory($this->ldapEntry('svc-backup'));

        $this->login('svc-backup', 'ldap-pass')->assertUnauthorized();
    }

    public function test_local_fallback_only_when_explicitly_allowed(): void
    {
        User::factory()->ldap('guid-1')->create(['username' => 'mmuster', 'password' => 'Notfall-1234!', 'is_local_login_allowed' => false]);
        $this->fakeDirectory(null); // FreeIPA nicht erreichbar bzw. Konto nicht gefunden

        $this->login('mmuster', 'Notfall-1234!')->assertUnauthorized();

        User::query()->where('username', 'mmuster')->update(['is_local_login_allowed' => true]);
        $this->login('mmuster', 'Notfall-1234!')->assertOk();
    }

    public function test_ldap_users_cannot_log_in_locally_when_ldap_is_disabled_without_fallback(): void
    {
        User::factory()->ldap('guid-1')->create(['username' => 'mmuster', 'password' => 'Lokal-1234!']);

        $this->login('mmuster', 'Lokal-1234!')->assertUnauthorized();
    }
}
