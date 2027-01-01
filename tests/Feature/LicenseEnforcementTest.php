<?php

namespace Tests\Feature;

use App\Exceptions\LicenseException;
use App\Models\ActivationRequest;
use App\Models\Customer;
use App\Models\SerialKey;
use App\Models\User;
use App\Services\CertificateSignerService;
use App\Services\LicenseService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LicenseEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();
        $pair = sodium_crypto_sign_keypair();
        config(['license.private_key' => sodium_bin2hex(sodium_crypto_sign_secretkey($pair))]);
        $this->publicKey = sodium_crypto_sign_publickey($pair);
    }

    private function key(array $attributes = [], array $customerAttributes = []): SerialKey
    {
        $customer = Customer::create($customerAttributes + [
            'name' => 'Test',
            'code' => 'T'.random_int(1000, 9999),
            'status' => 'active',
            'max_devices' => 10,
        ]);

        return SerialKey::create($attributes + [
            'customer_id' => $customer->id,
            'status' => 'active',
            'max_activations' => 1,
        ]);
    }

    private function requestId(SerialKey $key, string $fingerprint = 'pc-1'): string
    {
        return $this->postJson('/api/activation/request', [
            'serial_key' => $key->key_value,
            'device_fingerprint' => $fingerprint,
        ])->assertOk()->json('request_id');
    }

    private function activate(SerialKey $key, string $fingerprint = 'pc-1'): array
    {
        $id = $this->requestId($key, $fingerprint);
        app(LicenseService::class)->approve(ActivationRequest::where('request_id', $id)->firstOrFail());

        return $this->getJson('/api/activation/status/'.$id.'?device_fingerprint='.$fingerprint)
            ->assertOk()
            ->json();
    }

    private function check(array $activation, string $fingerprint = 'pc-1'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/activation/validate', [
            'license_id' => $activation['certificate']['license_id'],
            'device_fingerprint' => $fingerprint,
        ]);
    }

    public function test_offline_period_cannot_extend_beyond_paid_end(): void
    {
        $key = $this->key(['expires_at' => now()->addDays(2)]);
        $data = $this->activate($key)['certificate']['payload'];
        $this->assertSame($data['expires_at'], $data['lease_until']);
        $this->travel(3)->days();
        $this->assertTrue(now()->greaterThan($data['lease_until']));
    }

    public function test_certificate_is_signed_with_a_limited_lease_and_no_sync_secrets(): void
    {
        $key = $this->key(['expires_at' => now()->addYear()]);
        $key->customer->update([
            'sync_api_key' => 'customer-key',
            'sync_api_secret' => 'customer-secret',
        ]);

        $activation = $this->activate($key);
        $payload = $activation['certificate']['payload'];
        ksort($payload);

        $this->assertTrue(sodium_crypto_sign_verify_detached(
            sodium_hex2bin($activation['certificate']['signature']),
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $this->publicKey,
        ));
        $this->assertSame(2, $payload['cert_version']);
        $this->assertNotEmpty($payload['lease_until']);
        $this->assertTrue(now()->addDays(31)->greaterThan($payload['lease_until']));
        $this->assertArrayNotHasKey('sync_credentials', $activation);
        $this->assertStringNotContainsString('customer-secret', json_encode($activation));
    }

    public function test_status_requires_the_matching_device_fingerprint(): void
    {
        $key = $this->key(['expires_at' => now()->addYear()]);
        $id = $this->requestId($key);
        app(LicenseService::class)->approve(ActivationRequest::where('request_id', $id)->firstOrFail());

        $this->getJson('/api/activation/status/'.$id)
            ->assertStatus(422)
            ->assertJsonMissingPath('certificate');

        $this->getJson('/api/activation/status/'.$id.'?device_fingerprint=other-pc')
            ->assertNotFound()
            ->assertJsonMissingPath('certificate');

        $this->postJson('/api/activation/status/'.$id, ['device_fingerprint' => 'pc-1'])
            ->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('certificate.payload.device_fingerprint', 'pc-1');
    }

    public function test_ended_or_cancelled_subscriptions_are_refused(): void
    {
        $key = $this->key(['expires_at' => now()->addDays(5)]);
        $activation = $this->activate($key);
        $this->check($activation)->assertJsonPath('status', 'active')->assertJsonPath('certificate.payload.cert_version', 2);

        $key->customer->update(['status' => 'terminated']);
        $this->check($activation)->assertJsonPath('status', 'suspended')->assertJsonMissingPath('certificate');

        $key->customer->update(['status' => 'active']);
        $this->travel(6)->days();
        $this->check($activation)->assertJsonPath('status', 'expired');
    }

    public function test_expired_key_and_suspended_customer_cannot_request_activation(): void
    {
        $expired = $this->key(['expires_at' => now()->subDay()]);
        $this->postJson('/api/activation/request', [
            'serial_key' => $expired->key_value,
            'device_fingerprint' => 'pc-1',
        ])->assertForbidden();

        $suspended = $this->key([], ['status' => 'suspended']);
        $this->postJson('/api/activation/request', [
            'serial_key' => $suspended->key_value,
            'device_fingerprint' => 'pc-1',
        ])->assertForbidden();
    }

    public function test_device_limit_is_enforced(): void
    {
        $key = $this->key();
        $this->activate($key);

        $this->postJson('/api/activation/request', [
            'serial_key' => $key->key_value,
            'device_fingerprint' => 'pc-2',
        ])->assertForbidden();
    }

    public function test_two_pending_requests_cannot_both_be_approved_past_the_limit(): void
    {
        $key = $this->key(['max_activations' => 1, 'expires_at' => now()->addYear()]);
        $first = $this->requestId($key, 'pc-1');
        $second = $this->requestId($key, 'pc-2');

        $licenses = app(LicenseService::class);
        $licenses->approve(ActivationRequest::where('request_id', $first)->firstOrFail());

        try {
            $licenses->approve(ActivationRequest::where('request_id', $second)->firstOrFail());
            $this->fail('The second approval should have been refused.');
        } catch (LicenseException $e) {
            $this->assertSame('pending', ActivationRequest::where('request_id', $second)->value('status'));
        }

        $this->assertSame(1, ActivationRequest::where('status', 'approved')->count());
    }

    public function test_reactivate_rechecks_the_device_limit(): void
    {
        $key = $this->key(['max_activations' => 1, 'expires_at' => now()->addYear()]);
        $first = $this->requestId($key, 'pc-1');
        $licenses = app(LicenseService::class);
        $licenses->approve(ActivationRequest::where('request_id', $first)->firstOrFail());

        $approved = ActivationRequest::where('request_id', $first)->firstOrFail();
        $approved->update(['status' => 'revoked']);
        $approved->certificate->update(['revoked_at' => now()]);

        $second = $this->requestId($key, 'pc-2');
        $licenses->approve(ActivationRequest::where('request_id', $second)->firstOrFail());

        $this->expectException(LicenseException::class);
        $licenses->reactivate($approved->fresh());
    }

    public function test_console_approval_uses_the_same_licence_check(): void
    {
        $key = $this->key(['expires_at' => now()->subDay()]);
        $id = ActivationRequest::create([
            'request_id' => 'REQ-TEST-EXPIRED',
            'serial_key_id' => $key->id,
            'device_fingerprint' => 'pc-1',
            'status' => 'pending',
        ])->request_id;

        $this->artisan('activation:approve', ['request_id' => $id])->assertFailed();
        $this->assertSame('pending', ActivationRequest::where('request_id', $id)->value('status'));
    }

    public function test_customer_type_travels_inside_the_signed_licence(): void
    {
        $key = $this->key(['expires_at' => now()->addYear()]);
        $key->customer->update(['edition' => 'pharmacy']);

        $activation = $this->activate($key);
        $this->assertSame('pharmacy', $activation['certificate']['payload']['edition']);
        $this->assertSame('', $activation['certificate']['payload']['modules']);

        $key->customer->update(['edition' => 'laboratory', 'modules' => ['pharmacy' => 'frozen', 'hr' => null, 'ai' => 'off']]);
        $this->check($activation)
            ->assertJsonPath('certificate.payload.edition', 'laboratory')
            ->assertJsonPath('certificate.payload.modules', 'pharmacy:frozen,ai:off');
    }

    public function test_signing_refuses_a_missing_private_key(): void
    {
        config(['license.private_key' => '']);

        $this->expectException(\Exception::class);
        app(CertificateSignerService::class)->signCertificate(['license_id' => 'x']);
    }

    public function test_only_an_admin_can_open_the_panel(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $admin = User::factory()->admin()->create();

        $this->actingAs($staff)->get('/admin')->assertForbidden();
        $this->actingAs($admin)->get('/admin')->assertOk();
    }

    public function test_seeder_does_not_create_a_known_password(): void
    {
        $this->seed(DatabaseSeeder::class);

        $admin = User::where('email', 'admin@seeha.tech')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertFalse(Hash::check('password', $admin->password));
    }

    public function test_api_errors_hide_stack_traces_when_debug_is_off(): void
    {
        config(['app.debug' => false]);

        $this->getJson('/api/activation/status/REQ-MISSING?device_fingerprint=pc-1')
            ->assertNotFound()
            ->assertJsonMissingPath('trace')
            ->assertJsonMissingPath('exception')
            ->assertJsonPath('message', 'Activation request not found.');
    }
}
