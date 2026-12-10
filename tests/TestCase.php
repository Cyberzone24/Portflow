<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Modules\UserManagement\Support\Permissions;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests dürfen nie echte externe Dienste (Cybertools, UniFi, FreeIPA) aufrufen
        Http::preventStrayRequests();
        // Symfony schickt sonst „Accept-Language: en-us“; die Tests prüfen die deutschen Meldungen (#11)
        $this->withHeader('Accept-Language', 'de');
    }

    protected function admin(array $attributes = []): User
    {
        return User::factory()->role(Permissions::ROLE_ADMIN)->create($attributes);
    }

    protected function technician(array $attributes = []): User
    {
        return User::factory()->role(Permissions::ROLE_TECHNICIAN)->create($attributes);
    }

    protected function reader(array $attributes = []): User
    {
        return User::factory()->role(Permissions::ROLE_READER)->create($attributes);
    }
}
