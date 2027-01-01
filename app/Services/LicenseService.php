<?php

namespace App\Services;

use App\Exceptions\LicenseException;
use App\Models\ActivationCertificate;
use App\Models\ActivationRequest;
use App\Models\SerialKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LicenseService
{
    public const CERT_VERSION = 2;

    public function __construct(private CertificateSignerService $signer) {}

    /**
     * Why this key may not be used, including the device limit.
     * Pass the request being approved or reactivated so it is not counted against itself.
     */
    public function blockedReason(SerialKey $key, ?ActivationRequest $except = null): ?string
    {
        $key->loadMissing('customer');

        if ($reason = $key->blockedReason()) {
            return $reason;
        }

        if ($this->deviceLimitReached($key, $except)) {
            return 'device_limit';
        }

        return null;
    }

    public function deviceLimitReached(SerialKey $key, ?ActivationRequest $except = null): bool
    {
        $approved = ActivationRequest::query()
            ->where('serial_key_id', $key->id)
            ->where('status', 'approved')
            ->when($except, fn ($query) => $query->where('id', '!=', $except->id))
            ->count();

        if ($approved >= max(1, (int) $key->max_activations)) {
            return true;
        }

        $customer = $key->customer;
        $maxDevices = (int) ($customer?->max_devices ?? 0);

        // 999 is the panel's unlimited choice.
        if ($maxDevices > 0 && $maxDevices < 999) {
            $customerApproved = ActivationRequest::query()
                ->where('status', 'approved')
                ->whereHas('serialKey', fn ($query) => $query->where('customer_id', $customer->id))
                ->when($except, fn ($query) => $query->where('id', '!=', $except->id))
                ->count();

            if ($customerApproved >= $maxDevices) {
                return true;
            }
        }

        return false;
    }

    public function approve(ActivationRequest $request, ?int $reviewerId = null): ActivationCertificate
    {
        return DB::transaction(function () use ($request, $reviewerId) {
            $locked = ActivationRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $serial = SerialKey::query()->whereKey($locked->serial_key_id)->lockForUpdate()->firstOrFail();
            $serial->load('customer');

            if ($locked->status === 'approved') {
                $existing = ActivationCertificate::query()->where('activation_request_id', $locked->id)->first();
                if ($existing && $existing->revoked_at === null) {
                    return $existing;
                }
            }

            if (! in_array($locked->status, ['pending', 'rejected', 'revoked'], true)) {
                throw new LicenseException('This request cannot be approved.');
            }

            $this->assertUsable($serial, $locked);

            $certificate = $this->issue($locked, $serial);

            $locked->update([
                'status' => 'approved',
                'rejection_reason' => null,
                'reviewed_at' => now(),
                'reviewed_by' => $reviewerId,
            ]);

            return $certificate;
        });
    }

    public function reactivate(ActivationRequest $request, ?int $reviewerId = null): ActivationCertificate
    {
        return $this->approve($request, $reviewerId);
    }

    /**
     * Issue the certificate for an already approved request, or return the current one.
     */
    public function certificateFor(ActivationRequest $request): ActivationCertificate
    {
        return DB::transaction(function () use ($request) {
            $locked = ActivationRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $serial = SerialKey::query()->whereKey($locked->serial_key_id)->lockForUpdate()->firstOrFail();
            $serial->load('customer');

            if ($locked->status !== 'approved') {
                throw new LicenseException('This request is not approved.');
            }

            $certificate = ActivationCertificate::query()
                ->where('activation_request_id', $locked->id)
                ->lockForUpdate()
                ->first();

            if ($certificate && $certificate->revoked_at !== null) {
                throw new LicenseException('License has been revoked.', 403);
            }

            // An existing device keeps its seat. A missing certificate still has to fit the limit.
            $this->assertUsable($serial, $certificate ? $locked : $locked);

            if ($certificate) {
                if ($reason = $serial->blockedReason()) {
                    throw new LicenseException("Licence is {$reason}.");
                }

                return $certificate;
            }

            return $this->issue($locked, $serial);
        });
    }

    public function freshCertificate(ActivationCertificate $certificate): array
    {
        $certificate->loadMissing('serialKey.customer');
        $plan = $certificate->customer?->licensePlan()
            ?? $certificate->serialKey?->customer?->licensePlan()
            ?? [];

        $signed = $this->signer->lease(
            array_merge($certificate->certificate_data ?? [], $plan, [
                'cert_version' => self::CERT_VERSION,
                'license_id' => $certificate->license_id,
                'device_fingerprint' => $certificate->device_fingerprint,
            ]),
            $certificate->serialKey?->expires_at,
        );

        return [
            'license_id' => $certificate->license_id,
            'customer_id' => $certificate->customer_id,
            'device_fingerprint' => $certificate->device_fingerprint,
            'cert_version' => self::CERT_VERSION,
            'payload' => $signed['payload'],
            'signature' => $signed['signature'],
        ];
    }

    private function assertUsable(SerialKey $serial, ActivationRequest $request): void
    {
        if ($reason = $serial->blockedReason()) {
            throw new LicenseException("Licence is {$reason}.");
        }

        if ($this->deviceLimitReached($serial, $request->status === 'approved' ? $request : null)) {
            throw new LicenseException('This code has reached its device limit.');
        }
    }

    private function issue(ActivationRequest $request, SerialKey $serial): ActivationCertificate
    {
        $customer = $serial->customer;
        $existing = ActivationCertificate::query()->where('activation_request_id', $request->id)->first();

        if ($existing) {
            $existing->update(['revoked_at' => null]);

            return $existing->fresh();
        }

        $licenseId = (string) Str::uuid();
        $signed = $this->signer->lease(array_merge([
            'cert_version' => self::CERT_VERSION,
            'license_id' => $licenseId,
            'customer_id' => $customer->code,
            'customer_name' => $customer->name,
            'license_type' => $customer->license_type,
            'device_fingerprint' => $request->device_fingerprint,
            'max_devices' => $customer->max_devices,
            'issued_at' => now()->toIso8601String(),
            'features' => ['offline_mode', 'sync'],
        ], $customer->licensePlan()), $serial->expires_at);

        return ActivationCertificate::create([
            'activation_request_id' => $request->id,
            'serial_key_id' => $serial->id,
            'customer_id' => $customer->id,
            'device_fingerprint' => $request->device_fingerprint,
            'license_id' => $licenseId,
            'server_url' => $customer->hms_server_url ?? '',
            'api_url' => $customer->hms_api_url ?? '',
            'certificate_data' => $signed['payload'],
            'digital_signature' => $signed['signature'],
            'issued_at' => now(),
        ]);
    }
}
