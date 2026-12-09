<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OpenApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_openapi_document_covers_api_and_requires_login(): void
    {
        $this->getJson('/api/openapi.json')->assertUnauthorized();

        $doc = $this->actingAs($this->reader())->getJson('/api/openapi.json')->assertOk()->json();
        $this->assertStringStartsWith('3.1', $doc['openapi']);
        $this->assertSame('Portflow API', $doc['info']['title']);
        $this->assertSame([['token' => []]], $doc['security']);

        // Stichproben aus allen Bereichen, auch die Sensor-API; die Beschreibung selbst nicht
        foreach (['/v1/customers', '/v1/devices/{device}', '/v1/locations/{location}/scene', '/v1/customers/{customer}/import', '/sensor/v1/jobs/next', '/v1/me/preferences'] as $path) {
            $this->assertArrayHasKey($path, $doc['paths'], $path);
        }
        $this->assertArrayNotHasKey('/openapi.json', $doc['paths']);

        // Validierungsregeln landen als Schema im Request-Body
        $body = $doc['paths']['/v1/customers/{customer}/devices']['post']['requestBody']['content']['application/json']['schema'];
        $this->assertContains('name', $body['required']);
        $this->assertArrayHasKey('rack_position', $body['properties']);
        $this->assertArrayHasKey('port_groups', $body['properties']);

        // Ändern: dieselben Felder, aber keine Pflichtfelder
        $patch = $doc['paths']['/v1/devices/{device}']['patch']['requestBody']['content']['application/json']['schema'];
        $this->assertArrayHasKey('power_w', $patch['properties']);
        $this->assertEmpty($patch['required'] ?? []);

        // Anhänge als multipart/form-data
        $this->assertArrayHasKey('multipart/form-data', $doc['paths']['/v1/devices/{device}/attachments']['post']['requestBody']['content']);
    }
}
