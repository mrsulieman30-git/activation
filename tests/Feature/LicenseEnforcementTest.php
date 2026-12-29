<?php

namespace Tests\Feature;

use App\Models\ActivationRequest;
use App\Models\Customer;
use App\Models\SerialKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    private function key(array $attributes = []): SerialKey
    {
        $customer = Customer::create(['name' => 'Test', 'code' => 'T'.random_int(1000, 9999), 'status' => 'active']);

        return SerialKey::create($attributes + ['customer_id' => $customer->id, 'status' => 'active', 'max_activations' => 1]);
    }

    /** Request, approve and collect a certificate. */
    private function activate(SerialKey $key): array
    {
        $id = $this->postJson('/api/activation/request', ['serial_key' => $key->key_value, 'device_fingerprint' => 'pc-1'])
            ->assertOk()->json('request_id');
        ActivationRequest::where('request_id', $id)->update(['status' => 'approved']);

        return $this->getJson("/api/activation/status/{$id}")->assertOk()->json();
    }

    public function test_offline_period_cannot_extend_beyond_paid_end(): void
    {
        $key = $this->key(['expires_at'=>now()->addDays(2)]);
        $data = $this->activate($key)['certificate']['payload'];
        $this->assertSame($data['expires_at'], $data['lease_until']);
        $this->travel(3)->days();
        $this->assertTrue(now()->greaterThan($data['lease_until']));
    }

    private function check(array $activation): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/activation/validate', [
            'license_id' => $activation['certificate']['license_id'],
            'device_fingerprint' => 'pc-1',
        ]);
    }

    public function test_certificate_is_signed_with_a_limited_lease_and_no_shared_secrets(): void
    {
        $activation = $this->activate($this->key(['expires_at' => now()->addYear()]));
        $payload = $activation['certificate']['payload'];
        ksort($payload);

        $this->assertTrue(sodium_crypto_sign_verify_detached(
            sodium_hex2bin($activation['certificate']['signature']),
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $this->publicKey,
        ));
        $this->assertTrue(now()->addDays(31)->greaterThan($payload['lease_until']));
        $this->assertNull($activation['sync_credentials']);
    }

    public function test_ended_or_cancelled_subscriptions_are_refused(): void
    {
        $key = $this->key(['expires_at' => now()->addDays(5)]);
        $activation = $this->activate($key);
        $this->check($activation)->assertJsonPath('status', 'active');

        $key->customer->update(['status' => 'terminated']);
        $this->check($activation)->assertJsonPath('status', 'suspended')->assertJsonMissingPath('certificate');

        $key->customer->update(['status' => 'active']);
        $this->travel(6)->days();
        $this->check($activation)->assertJsonPath('status', 'expired');
    }

    public function test_device_limit_is_enforced(): void
    {
        $key = $this->key();
        $this->activate($key);

        $this->postJson('/api/activation/request', ['serial_key' => $key->key_value, 'device_fingerprint' => 'pc-2'])
            ->assertForbidden();
    }

    public function test_customer_type_travels_inside_the_signed_licence(): void
    {
        $key = $this->key(['expires_at' => now()->addYear()]);
        $key->customer->update(['edition' => 'pharmacy']);

        $activation = $this->activate($key);
        $this->assertSame('pharmacy', $activation['certificate']['payload']['edition']);
        $this->assertSame('', $activation['certificate']['payload']['modules']);

        // A change in the panel reaches the installation at its next check.
        $key->customer->update(['edition' => 'laboratory', 'modules' => ['pharmacy' => 'frozen', 'hr' => null, 'ai' => 'off']]);
        $this->check($activation)
            ->assertJsonPath('certificate.payload.edition', 'laboratory')
            ->assertJsonPath('certificate.payload.modules', 'pharmacy:frozen,ai:off');
    }
}
