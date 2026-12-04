<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_and_version_are_public(): void
    {
        $this->get('/up')->assertOk();
        $this->getJson('/api/version')->assertOk()->assertJsonPath('name', 'Portflow');
    }

    public function test_api_requires_authentication(): void
    {
        $this->getJson('/api/user')->assertUnauthorized();
        $this->getJson('/api/v1/customers')->assertUnauthorized();
    }
}
