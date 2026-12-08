<?php

namespace Modules\Sensors\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\IpRange;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Tests\NetworkFixtures;
use Modules\Security\Models\Finding;
use Modules\Security\Services\Cpe;
use Modules\Security\Services\CveLookup;
use Modules\Sensors\Models\ScanHost;
use Modules\Sensors\Models\ScanPolicy;
use Modules\Sensors\Models\Sensor;
use Modules\Sensors\Models\VulnObservation;
use Modules\Sensors\Services\ScanScope;
use Modules\Sensors\Services\SensorJobs;
use Tests\TestCase;

class SensorTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sensors.poll_wait_seconds' => 0]);
        $this->buildNetwork(Customer::factory()->create(['features' => ['network_scan']]));
        IpRange::create(['customer_id' => $this->customer->id, 'site_id' => $this->site->id, 'cidr' => '10.0.0.0/24', 'name' => 'LAN']);
        IpRange::create(['customer_id' => $this->customer->id, 'cidr' => '10.0.20.0/22', 'name' => 'Server']);
    }

    /** Sensor anlegen und einschreiben → [Sensor, Token] */
    private function enrolledSensor(array $attrs = []): array
    {
        $res = $this->actingAs($this->technician())->postJson("/api/v1/customers/{$this->customer->id}/sensors", $attrs + ['name' => 'Sensor Zentrale'])->assertCreated();
        $token = $this->postJson('/api/sensor/v1/enroll', ['token' => $res->json('data.enrollment_token'), 'hostname' => 'pf-sensor', 'version' => '0.1.0', 'capabilities' => ['discovery']])
            ->assertCreated()->json('data.token');
        app('auth')->forgetGuards();

        return [Sensor::findOrFail($res->json('data.id')), $token];
    }

    private function sensorApi(string $token): self
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }

    public function test_scope_normalization(): void
    {
        $this->assertSame('10.0.10.0/24', ScanScope::normalize('10.0.10.7/24'));
        $this->assertSame('10.0.10.7/32', ScanScope::normalize('10.0.10.7'));
        $this->assertNull(ScanScope::normalize('2001:db8::/64'));
        $this->assertNull(ScanScope::normalize('10.0.0.0/33'));
        $this->assertTrue(ScanScope::covered('10.0.0.9', ['10.0.0.0/28']));
    }

    public function test_enrollment_is_single_use_and_tokens_are_hashed(): void
    {
        $this->actingAs($this->reader())->postJson("/api/v1/customers/{$this->customer->id}/sensors", ['name' => 'X'])->assertForbidden();
        $res = $this->actingAs($this->technician())->postJson("/api/v1/customers/{$this->customer->id}/sensors", ['name' => 'Sensor', 'site_id' => $this->site->id])
            ->assertCreated()->assertJsonPath('data.state', 'pending');
        $enrollment = $res->json('data.enrollment_token');
        $this->assertStringStartsWith('pfe_', $enrollment);
        app('auth')->forgetGuards();

        $token = $this->postJson('/api/sensor/v1/enroll', ['token' => $enrollment, 'version' => '0.1.0'])->assertCreated()->json('data.token');
        $this->assertStringStartsWith('pfs_', $token);
        $this->postJson('/api/sensor/v1/enroll', ['token' => $enrollment])->assertUnauthorized();

        $sensor = Sensor::firstOrFail();
        $this->assertSame([hash('sha256', $token), null, '0.1.0'], [$sensor->token_hash, $sensor->enrollment_hash, $sensor->version]);
        $this->assertStringNotContainsString($token, json_encode($sensor->toArray()));

        // Abgelaufenes Enrollment
        $again = $sensor->issueEnrollmentToken();
        Carbon::setTestNow(now()->addHours(25));
        $this->postJson('/api/sensor/v1/enroll', ['token' => $again])->assertUnauthorized();
        Carbon::setTestNow();

        // Heartbeat, Rotation, Sperre
        $this->sensorApi($token)->postJson('/api/sensor/v1/heartbeat', ['version' => '0.1.1'])->assertOk()->assertJsonPath('data.name', 'Sensor');
        $this->assertSame('online', $sensor->refresh()->state());
        $new = $this->sensorApi($token)->postJson('/api/sensor/v1/rotate')->assertOk()->json('data.token');
        $this->sensorApi($token)->postJson('/api/sensor/v1/heartbeat')->assertUnauthorized();
        $this->sensorApi($new)->postJson('/api/sensor/v1/heartbeat')->assertOk();

        $this->actingAs($this->technician())->postJson("/api/v1/sensors/{$sensor->id}/revoke")->assertOk()->assertJsonPath('data.state', 'revoked');
        app('auth')->forgetGuards();
        $this->sensorApi($new)->postJson('/api/sensor/v1/heartbeat')->assertUnauthorized();
    }

    public function test_scan_requires_contract_feature_and_targets_in_scope(): void
    {
        [$sensor] = $this->enrolledSensor(['site_id' => $this->site->id]);
        $url = "/api/v1/customers/{$this->customer->id}/scans";
        $tech = $this->technician();

        // ohne Vertragsmerkmal gesperrt
        $this->customer->update(['features' => []]);
        $this->actingAs($tech)->postJson($url, ['type' => 'discovery', 'targets' => ['10.0.0.0/24']])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'network_scan'));
        $this->customer->update(['features' => ['network_scan']]);

        // außerhalb der dokumentierten Bereiche bzw. des Standorts (Server-Netz hat keinen Standort → erlaubt), zu groß, fremder Sensor
        $this->actingAs($tech)->postJson($url, ['type' => 'discovery', 'targets' => ['192.168.1.0/24']])->assertUnprocessable();
        $this->actingAs($tech)->postJson($url, ['type' => 'discovery', 'targets' => ['10.0.0.0/16']])->assertUnprocessable();
        config(['sensors.discovery.max_addresses' => 256]);
        $this->actingAs($tech)->postJson($url, ['type' => 'discovery', 'targets' => ['10.0.20.0/22']])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'Zu viele'));
        $other = Sensor::create(['customer_id' => Customer::factory()->create()->id, 'name' => 'Fremd']);
        $other->forceFill(['enrolled_at' => now()])->save();
        $this->actingAs($tech)->postJson($url, ['type' => 'discovery', 'targets' => ['10.0.0.0/24'], 'sensor_id' => $other->id])->assertUnprocessable();

        ScanPolicy::create(['customer_id' => $this->customer->id, 'exclusions' => ['10.0.0.200/32'], 'max_rate' => 50]);
        $range = IpRange::query()->where('cidr', '10.0.0.0/24')->first();
        $job = $this->actingAs($tech)->postJson($url, ['type' => 'discovery', 'ip_range_ids' => [$range->id], 'exclude' => ['10.0.0.201']])
            ->assertCreated()->assertJsonPath('data.status', 'queued')->json('data');
        $this->assertSame(['targets' => ['10.0.0.0/24'], 'exclude' => ['10.0.0.200/32', '10.0.0.201/32'], 'top_ports' => 100, 'max_rate' => 50, 'service_detection' => true], $job['params']);
        $this->assertSame($sensor->id, $job['sensor']['id']);
        $this->assertSame(1, JournalEntry::query()->where('action', 'scan_requested')->count());

        // Leser sieht Aufträge, darf aber keine anlegen
        $reader = $this->reader();
        $this->customer->users()->attach($reader);
        $this->actingAs($reader)->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('allowed.discovery', true);
        $this->actingAs($reader)->postJson($url, ['type' => 'discovery', 'targets' => ['10.0.0.0/24']])->assertForbidden();
    }

    public function test_sensor_claims_job_and_delivers_results(): void
    {
        [$sensor, $token] = $this->enrolledSensor();
        $this->switch->update(['mgmt_ip' => '10.0.0.2']);
        $job = app(SensorJobs::class)->create('discovery', $this->customer, $this->technician(), ['10.0.0.0/24'], $sensor, ['10.0.0.200']);

        // Scan-Fenster geschlossen → nichts abholen
        $policy = ScanPolicy::create(['customer_id' => $this->customer->id, 'window_start' => now()->addHours(2)->format('H:i'), 'window_end' => now()->addHours(3)->format('H:i')]);
        $this->sensorApi($token)->getJson('/api/sensor/v1/jobs/next?wait=0')->assertNoContent();
        $policy->delete();

        $claimed = $this->sensorApi($token)->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk();
        $this->assertSame([$job->id, 'discovery', ['10.0.0.0/24']], [$claimed->json('data.id'), $claimed->json('data.type'), $claimed->json('data.params.targets')]);
        $this->assertSame('running', $job->refresh()->status);
        $this->sensorApi($token)->getJson('/api/sensor/v1/jobs/next?wait=0')->assertNoContent();

        $result = ['status' => 'done', 'result' => ['scanner' => 'nmap 7.94', 'command' => 'nmap -oX - …', 'hosts' => [
            ['ip' => '10.0.0.2', 'mac' => 'aa-bb-cc-00-00-01', 'services' => [['port' => 23, 'proto' => 'tcp', 'service' => 'telnet'], ['port' => 80, 'proto' => 'tcp', 'service' => 'http'], ['port' => 443, 'proto' => 'tcp', 'service' => 'https']]],
            ['ip' => '10.0.0.77', 'mac' => '00:11:22:33:44:55', 'vendor' => 'Raspberry Pi', 'hostname' => 'pi', 'services' => [['port' => 22, 'proto' => 'tcp', 'service' => 'ssh', 'product' => 'OpenSSH', 'version' => '9.2']]],
            ['ip' => '10.0.0.200', 'services' => []],   // ausgeschlossen
            ['ip' => '192.168.5.5', 'services' => []],  // außerhalb des Auftrags
        ]]];

        // anderer Sensor darf nicht liefern
        [, $otherToken] = $this->enrolledSensor(['name' => 'Zweiter']);
        $this->sensorApi($otherToken)->postJson("/api/sensor/v1/jobs/{$job->id}/result", $result)->assertNotFound();

        $this->sensorApi($token)->postJson("/api/sensor/v1/jobs/{$job->id}/result", $result)->assertOk()
            ->assertJsonPath('data.status', 'done')->assertJsonPath('data.result.hosts', 2)->assertJsonPath('data.result.ignored', 2)
            ->assertJsonPath('data.result.scanner', 'nmap 7.94');
        $this->sensorApi($token)->postJson("/api/sensor/v1/jobs/{$job->id}/result", $result)->assertStatus(409);

        $hosts = ScanHost::query()->orderBy('ip')->get()->keyBy('ip');
        $this->assertSame(['10.0.0.2', '10.0.0.77'], $hosts->keys()->all());
        $this->assertSame($this->switch->id, $hosts['10.0.0.2']->device_id);
        $this->assertSame(['00:11:22:33:44:55', 'Raspberry Pi', 'OpenSSH'], [$hosts['10.0.0.77']->mac_address, $hosts['10.0.0.77']->vendor, $hosts['10.0.0.77']->services[0]['product']]);
        $this->assertSame(1, JournalEntry::query()->where('action', 'scan_finished')->count());

        // Folgeprüfung lief automatisch (Event NetworkObserved)
        $this->assertEqualsCanonicalizing(['SW-CORE-01: Telnet (unverschlüsselt) auf Port 23', 'SW-CORE-01: Management über HTTP auf Port 80'],
            Finding::query()->where('rule', 'scan.insecure_service')->pluck('title')->all());
        $this->assertSame(['00:11:22:33:44:55'], Finding::query()->where('rule', 'scan.unknown_host')->pluck('fingerprint')->all());

        // Ergebnis in der Benutzer-API
        $this->actingAs($this->technician())->getJson("/api/v1/scans/{$job->id}")->assertOk()->assertJsonCount(2, 'data.hosts')->assertJsonPath('data.hosts.0.device.name', 'SW-CORE-01');
        $this->actingAs($this->technician())->getJson("/api/v1/customers/{$this->customer->id}/scan-hosts?unknown=1")->assertOk()->assertJsonCount(1, 'data');
    }

    /** NVD-Antwort für die Tests: Treffer per Bereich, exakter Version, „alle Versionen“ und unpassende */
    private static function nvdResponse(): array
    {
        $cve = fn ($id, $score, $sev, $matches, $extra = []) => ['cve' => $extra + [
            'id' => $id, 'vulnStatus' => 'Analyzed', 'published' => '2099-01-02T00:00:00.000',
            'descriptions' => [['lang' => 'en', 'value' => "Beschreibung {$id}"]],
            'metrics' => ['cvssMetricV31' => [['type' => 'Primary', 'cvssData' => ['baseScore' => $score, 'baseSeverity' => $sev, 'vectorString' => 'CVSS:3.1/AV:N']]]],
            'configurations' => [['nodes' => [['operator' => 'OR', 'negate' => false, 'cpeMatch' => $matches]]]],
        ]];
        $m = fn ($criteria, $range = []) => ['vulnerable' => true, 'criteria' => $criteria] + $range;

        return ['resultsPerPage' => 5, 'startIndex' => 0, 'totalResults' => 5, 'vulnerabilities' => [
            $cve('CVE-2099-0001', 6.5, 'MEDIUM', [$m('cpe:2.3:a:openbsd:openssh:*:*:*:*:*:*:*:*', ['versionEndExcluding' => '8.0'])], ['cisaExploitAdd' => '2099-02-01']),
            $cve('CVE-2099-0002', 9.8, 'CRITICAL', [$m('cpe:2.3:a:openbsd:openssh:7.4:p1:*:*:*:*:*:*')]),
            $cve('CVE-2099-0003', 7.5, 'HIGH', [$m('cpe:2.3:a:openbsd:openssh:*:*:*:*:*:*:*:*')]),
            $cve('CVE-2099-0004', 8.0, 'HIGH', [$m('cpe:2.3:a:openbsd:openssh:6.6:*:*:*:*:*:*:*')]),
            $cve('CVE-2099-0005', 8.0, 'HIGH', [$m('cpe:2.3:a:openbsd:openssh:*:*:*:*:*:*:*:*', ['versionEndIncluding' => '7.3'])]),
        ]];
    }

    public function test_vulnerability_scan_with_cve_lookup_and_nuclei(): void
    {
        config(['security.cve.request_interval' => 0, 'security.cve.backoff_seconds' => 0]);
        Http::fake(['services.nvd.nist.gov/*' => Http::response(self::nvdResponse())]);
        [$sensor, $token] = $this->enrolledSensor();
        $this->switch->update(['mgmt_ip' => '10.0.0.2']);
        $url = "/api/v1/customers/{$this->customer->id}/scans";
        $tech = $this->technician();

        // Vertragsmerkmal und Sensor-Fähigkeit nötig
        $this->actingAs($tech)->postJson($url, ['type' => 'vulnerability', 'targets' => ['10.0.0.0/28']])->assertUnprocessable()
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'vulnerability_scan'));
        $this->customer->update(['features' => ['network_scan', 'vulnerability_scan']]);
        $this->actingAs($tech)->getJson($url)->assertJsonPath('allowed.vulnerability', true);
        $this->actingAs($tech)->postJson($url, ['type' => 'vulnerability', 'targets' => ['10.0.0.0/28']])->assertUnprocessable()
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Sensor aktualisieren'));
        $this->sensorApi($token)->postJson('/api/sensor/v1/heartbeat', ['capabilities' => ['discovery', 'vulnerability', 'nuclei']])->assertOk();

        $job = $this->actingAs($tech)->postJson($url, ['type' => 'vulnerability', 'targets' => ['10.0.0.0/28']])->assertCreated()->json('data');
        $this->assertSame([1000, 7, true], [$job['params']['top_ports'], $job['params']['version_intensity'], $job['params']['nuclei']]);
        app('auth')->forgetGuards();
        $this->sensorApi($token)->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk()->assertJsonPath('data.type', 'vulnerability');

        $ssh = ['port' => 22, 'proto' => 'tcp', 'service' => 'ssh', 'product' => 'OpenSSH', 'version' => '7.4p1 Debian 10+deb9u7', 'cpe' => ['cpe:/a:openbsd:openssh:7.4p1', 'cpe:/o:linux:linux_kernel']];
        $result = ['status' => 'done', 'result' => ['scanner' => 'nmap 7.95', 'hosts' => [
            ['ip' => '10.0.0.2', 'services' => [$ssh, ['port' => 443, 'proto' => 'tcp', 'service' => 'https', 'cpe' => ['cpe:/a:lighttpd:lighttpd']]]],
            ['ip' => '10.0.0.9', 'services' => [['port' => 80, 'proto' => 'tcp', 'service' => 'http']]],
        ], 'findings' => [
            ['ip' => '10.0.0.9', 'port' => 80, 'template' => 'git-config', 'name' => 'Git Config Disclosure', 'severity' => 'medium', 'matched_at' => 'http://10.0.0.9/.git/config'],
            ['ip' => '10.0.0.9', 'port' => 80, 'template' => 'tech-detect', 'name' => 'Wappalyzer', 'severity' => 'info'],
            ['ip' => '192.168.9.9', 'port' => 80, 'template' => 'x', 'name' => 'fremd', 'severity' => 'critical'],
        ]]];
        $this->sensorApi($token)->postJson("/api/sensor/v1/jobs/{$job['id']}/result", $result)->assertOk()
            ->assertJsonPath('data.result.versions', 1)->assertJsonPath('data.result.nuclei_findings', 2);

        // CPE ohne Version und OS-CPE werden nicht abgefragt; eine NVD-Abfrage, lokal nachgeprüft
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains(urldecode($r->url()), 'virtualMatchString=cpe:2.3:a:openbsd:openssh:7.4p1:*:*:*:*:*:*:*'));
        $finding = Finding::query()->where('rule', 'vuln.cve')->sole();
        $this->assertSame(['critical', 'CVE-2099-0001', 'scan', '10.0.0.2', 'tcp/22', 'Device'], [$finding->severity, $finding->cve, $finding->source, $finding->host, $finding->service, $finding->subject_type]);
        $this->assertSame(['CVE-2099-0001', 'CVE-2099-0002'], array_column($finding->data['cves'], 'id'));
        $this->assertTrue($finding->data['backport_possible']);
        $this->assertStringContainsString('aktiv ausgenutzt', $finding->details);
        // Nuclei: „info“ liegt unter der Standardschwelle, fremde Adressen werden verworfen
        $this->assertSame(['10.0.0.9:80:git-config'], Finding::query()->where('rule', 'vuln.nuclei')->pluck('fingerprint')->all());

        // Nutzer-API zeigt die Ergebnisse des Jobs
        $this->actingAs($tech)->getJson("/api/v1/scans/{$job['id']}")->assertOk()->assertJsonCount(3, 'data.vulnerabilities')
            ->assertJsonPath('data.hosts.0.services.0.cpe.0', 'cpe:/a:openbsd:openssh:7.4p1');

        // Erneute Prüfung nutzt den Cache; eine Discovery ändert den Schwachstellen-Stand nicht
        $this->actingAs($tech)->postJson("/api/v1/customers/{$this->customer->id}/security/check")->assertOk();
        Http::assertSentCount(1);
        $discovery = app(SensorJobs::class)->create('discovery', $this->customer, $tech, ['10.0.0.0/28'], $sensor);
        app('auth')->forgetGuards();
        $this->sensorApi($token)->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk();
        $this->sensorApi($token)->postJson("/api/sensor/v1/jobs/{$discovery->id}/result", ['status' => 'done', 'result' => ['hosts' => [['ip' => '10.0.0.2', 'services' => []]]]])->assertOk();
        $this->assertSame('open', $finding->refresh()->status);

        // Neuer Schwachstellen-Scan ohne die alte Version: Befunde behoben
        $next = app(SensorJobs::class)->create('vulnerability', $this->customer, $tech, ['10.0.0.0/28'], $sensor->refresh());
        app('auth')->forgetGuards();
        $this->sensorApi($token)->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk();
        $this->sensorApi($token)->postJson("/api/sensor/v1/jobs/{$next->id}/result", ['status' => 'done', 'result' => ['hosts' => [
            ['ip' => '10.0.0.2', 'services' => [array_merge($ssh, ['version' => '9.9p1', 'cpe' => ['cpe:/a:openbsd:openssh:9.9p1']])]],
        ]]])->assertOk();
        $this->assertSame('fixed', $finding->refresh()->status);
        $this->assertSame('fixed', Finding::query()->where('rule', 'vuln.nuclei')->value('status'));
        $this->assertSame(['cpe:/a:openbsd:openssh:9.9p1'], VulnObservation::query()->pluck('cpe')->all());
    }

    public function test_nvd_errors_are_cached_briefly_and_keep_old_data(): void
    {
        config(['security.cve.request_interval' => 0, 'security.cve.backoff_seconds' => 0]);
        Http::fakeSequence('services.nvd.nist.gov/*')->push(self::nvdResponse())->push('down', 500)->push(['message' => 'limit'], 403)->push(['message' => 'limit'], 403)->push(['message' => 'limit'], 403);
        $lookup = app(CveLookup::class);
        $cpe = 'cpe:/a:openbsd:openssh:7.4p1';

        $this->assertSame(1, $lookup->refresh([$cpe, 'cpe:/a:lighttpd:lighttpd']));
        $this->assertCount(2, $lookup->cached($cpe));
        $this->assertSame(0, $lookup->refresh([$cpe]));                     // frisch im Cache

        Carbon::setTestNow(now()->addDays(8));                              // veraltet → neu abfragen, Fehler behält alte Daten
        $this->assertSame(1, $lookup->refresh([$cpe]));
        $this->assertCount(2, $lookup->cached($cpe));
        $this->assertStringContainsString('HTTP 500', DB::table('cve_cache')->value('error'));

        // Ratenlimit: drei Versuche, dann Fehler ohne Ausnahme
        $this->assertSame(1, $lookup->refresh(['cpe:/a:openbsd:openssh:9.9p1']));
        $this->assertNull($lookup->cached('cpe:/a:openbsd:openssh:9.9p1'));
        $this->assertSame(0, $lookup->refresh(['cpe:/a:openbsd:openssh:9.9p1'])); // Fehler wird nicht sofort wiederholt
        Carbon::setTestNow();
    }

    public function test_cpe_conversion_and_version_comparison(): void
    {
        $this->assertSame('cpe:2.3:a:f5:nginx:1.18.0:*:*:*:*:*:*:*', Cpe::fromNmap('cpe:/a:igor_sysoev:nginx:1.18.0')['query']);
        $this->assertSame('cpe:2.3:a:vendor:prod:1.0\\+b:*:*:*:*:*:*:*', Cpe::fromNmap('cpe:/a:vendor:prod:1.0%2bb')['query']);
        $this->assertNull(Cpe::fromNmap('cpe:/a:lighttpd:lighttpd'));
        $this->assertSame(0, Cpe::compare('1.18', '1.18.0'));
        $this->assertSame(1, Cpe::compare('7.4p1', '7.4'));
        $this->assertSame(-1, Cpe::compare('2.0rc1', '2.0'));
        $this->assertSame(1, Cpe::compare('2.4.29', '2.4.3'));
        $cpe = Cpe::fromNmap('cpe:/a:apache:http_server:2.4.29');
        $this->assertTrue(Cpe::matches(['vulnerable' => true, 'criteria' => 'cpe:2.3:a:apache:http_server:*:*:*:*:*:*:*:*', 'versionStartIncluding' => '2.4.0', 'versionEndExcluding' => '2.4.30'], $cpe));
        $this->assertFalse(Cpe::matches(['vulnerable' => true, 'criteria' => 'cpe:2.3:a:apache:http_server:*:*:*:*:*:*:*:*', 'versionEndExcluding' => '2.4.29'], $cpe));
        $this->assertFalse(Cpe::matches(['vulnerable' => false, 'criteria' => 'cpe:2.3:a:apache:http_server:2.4.29:*:*:*:*:*:*:*'], $cpe));
    }

    public function test_failed_cancelled_and_expired_jobs(): void
    {
        [$sensor, $token] = $this->enrolledSensor();
        $jobs = app(SensorJobs::class);
        $tech = $this->technician();

        $a = $jobs->create('discovery', $this->customer, $tech, ['10.0.0.0/28'], $sensor);
        $this->sensorApi($token)->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk();
        $this->sensorApi($token)->postJson("/api/sensor/v1/jobs/{$a->id}/result", ['status' => 'failed', 'error' => 'nmap nicht gefunden'])->assertOk();
        $this->assertSame(['failed', 'nmap nicht gefunden'], [$a->refresh()->status, $a->error]);

        $b = $jobs->create('discovery', $this->customer, $tech, ['10.0.0.0/28'], $sensor);
        $this->actingAs($tech)->postJson("/api/v1/scans/{$b->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        app('auth')->forgetGuards();
        $this->sensorApi($token)->getJson('/api/sensor/v1/jobs/next?wait=0')->assertNoContent();

        $c = $jobs->create('discovery', $this->customer, $tech, ['10.0.0.0/28'], $sensor);
        $d = $jobs->create('discovery', $this->customer, $tech, ['10.0.0.0/28'], $sensor);
        $this->sensorApi($token)->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk()->assertJsonPath('data.id', $c->id);
        Carbon::setTestNow(now()->addDays(2));
        $this->assertSame(2, $jobs->expire());
        Carbon::setTestNow();
        $this->assertSame(['failed', 'expired'], [$c->refresh()->status, $d->refresh()->status]);
    }

    public function test_local_sensor_serves_customers_without_own_sensor(): void
    {
        $this->artisan('sensor:local')->assertSuccessful()->expectsOutputToContain('pfe_');
        $local = Sensor::query()->whereNull('customer_id')->sole();
        $token = $local->issueEnrollmentToken();
        $sensorToken = $this->postJson('/api/sensor/v1/enroll', ['token' => $token])->assertCreated()->json('data.token');

        $job = app(SensorJobs::class)->create('discovery', $this->customer, $this->technician(), ['10.0.0.5'], null);
        $this->assertSame($local->id, $job->sensor_id);
        $this->sensorApi($sensorToken)->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk()->assertJsonPath('data.params.targets', ['10.0.0.5/32']);

        // Sensoren-Liste zeigt den lokalen Sensor
        $this->actingAs($this->technician())->getJson("/api/v1/customers/{$this->customer->id}/sensors")->assertOk()->assertJsonPath('local.name', 'Lokaler Sensor');
        // lokaler Sensor nur mit integrations.manage verwaltbar
        $this->actingAs($this->technician())->postJson("/api/v1/sensors/{$local->id}/revoke")->assertForbidden();
    }

    public function test_scan_policy_per_site(): void
    {
        $url = "/api/v1/customers/{$this->customer->id}/scan-policies";
        $tech = $this->technician();
        $this->actingAs($tech)->putJson($url, ['exclusions' => ['10.0.0.9', 'kaputt']])->assertUnprocessable();
        $this->actingAs($tech)->putJson($url, ['exclusions' => ['10.0.0.9'], 'window_start' => '22:00', 'window_end' => '05:00', 'max_rate' => 100])->assertOk();
        $this->actingAs($tech)->putJson($url, ['site_id' => $this->site->id, 'exclusions' => ['10.0.0.64/26'], 'top_ports' => 20])->assertOk();
        $this->actingAs($tech)->getJson($url)->assertOk()->assertJsonCount(2, 'data');

        $policy = app(ScanScope::class)->policy($this->customer->id, $this->site->id);
        $this->assertSame([['10.0.0.64/26', '10.0.0.9/32'], 100, 20], [$policy['exclusions'], $policy['max_rate'], $policy['top_ports']]);
        $this->assertTrue($policy['window']->inWindow(now()->setTime(23, 30)));
        $this->assertTrue($policy['window']->inWindow(now()->setTime(4, 0)));
        $this->assertFalse($policy['window']->inWindow(now()->setTime(12, 0)));
    }
}
