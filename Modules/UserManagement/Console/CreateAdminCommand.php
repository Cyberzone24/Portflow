<?php

namespace Modules\UserManagement\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Modules\UserManagement\Support\Permissions;

/**
 * Lokales Administrator-Konto anlegen oder Passwort neu setzen (Erstinstallation, Notfall bei LDAP-Ausfall).
 * Kein Mailversand nötig.
 */
class CreateAdminCommand extends Command
{
    protected $signature = 'portflow:create-admin {username} {--name=} {--email=} {--password= : Nur für Automatisierung; sonst wird abgefragt}';

    protected $description = 'Lokales Administrator-Konto anlegen oder dessen Passwort zurücksetzen';

    public function handle(): int
    {
        $username = (string) $this->argument('username');
        $password = (string) ($this->option('password') ?? $this->secret('Passwort (mind. 12 Zeichen)'));

        $validator = Validator::make(
            ['username' => $username, 'password' => $password, 'email' => $this->option('email')],
            ['username' => ['required', 'regex:/^[A-Za-z0-9._-]{2,64}$/'], 'password' => ['required', 'string', 'min:12'], 'email' => ['nullable', 'email']],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        Permissions::seed();
        $user = User::query()->firstOrNew(['username' => $username]);
        if ($user->exists && $user->isLdapUser()) {
            $this->error('Dieses Konto kommt aus FreeIPA. Lokale Konten bitte mit eigenem Namen anlegen (z. B. „admin-notfall“).');

            return self::FAILURE;
        }
        $user->fill([
            'name' => $this->option('name') ?: ($user->name ?: $username),
            'email' => $this->option('email') ?: $user->email,
            'password' => $password,
            'is_active' => true,
        ])->save();
        $user->assignRole(Permissions::ROLE_ADMIN);

        $this->info(($user->wasRecentlyCreated ? 'Angelegt' : 'Aktualisiert').": {$user->username} (Administrator)");

        return self::SUCCESS;
    }
}
