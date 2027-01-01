<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\LicenseException;
use App\Http\Controllers\Controller;
use App\Models\ActivationCertificate;
use App\Models\ActivationRequest;
use App\Models\LicenseValidation;
use App\Models\SerialKey;
use App\Services\LicenseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ActivationApiController extends Controller
{
    public function __construct(private LicenseService $licenses) {}

    public function requestActivation(Request $request)
    {
        $request->validate([
            'serial_key' => 'required|string',
            'device_fingerprint' => 'required|string',
            'device_name' => 'nullable|string',
            'app_version' => 'nullable|string',
            'os_version' => 'nullable|string',
        ]);

        try {
            return DB::transaction(function () use ($request) {
                $serialKey = SerialKey::query()
                    ->where('key_value', $request->serial_key)
                    ->lockForUpdate()
                    ->first();

                if (! $serialKey) {
                    return response()->json(['message' => 'Invalid activation code.'], 404);
                }

                $serialKey->load('customer');

                if ($reason = $serialKey->blockedReason()) {
                    return response()->json(['message' => "Serial key is {$reason}."], 403);
                }

                if ($serialKey->hardware_fingerprint && $serialKey->hardware_fingerprint !== $request->device_fingerprint) {
                    return response()->json(['message' => 'Hardware fingerprint mismatch. This code is generated for a different machine.'], 403);
                }

                $existingRequest = ActivationRequest::query()
                    ->where('serial_key_id', $serialKey->id)
                    ->where('device_fingerprint', $request->device_fingerprint)
                    ->lockForUpdate()
                    ->first();

                if ($existingRequest) {
                    return response()->json([
                        'api_version' => LicenseService::CERT_VERSION,
                        'status' => $existingRequest->status === 'approved' ? 'approved' : $existingRequest->status,
                        'request_id' => $existingRequest->request_id,
                        'message' => match ($existingRequest->status) {
                            'approved' => 'Device already activated.',
                            'pending' => 'Awaiting administrator approval.',
                            'rejected' => 'Activation request was rejected.',
                            default => 'Activation request was revoked.',
                        },
                    ]);
                }

                if ($this->licenses->deviceLimitReached($serialKey)) {
                    return response()->json(['message' => 'This code has reached its device limit.'], 403);
                }

                $activationRequest = ActivationRequest::create([
                    'request_id' => 'REQ-'.date('Y').'-'.strtoupper(Str::random(8)),
                    'serial_key_id' => $serialKey->id,
                    'device_fingerprint' => $request->device_fingerprint,
                    'device_name' => $request->device_name,
                    'app_version' => $request->app_version,
                    'os_version' => $request->os_version,
                    'status' => 'pending',
                ]);

                return response()->json([
                    'api_version' => LicenseService::CERT_VERSION,
                    'status' => 'pending',
                    'request_id' => $activationRequest->request_id,
                    'message' => 'Activation request submitted. Awaiting administrator approval.',
                ]);
            });
        } catch (LicenseException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
    }

    public function checkStatus(Request $request, string $requestId)
    {
        $fingerprint = (string) $request->input('device_fingerprint', '');

        if ($fingerprint === '') {
            return response()->json(['message' => 'device_fingerprint is required.'], 422);
        }

        $activationRequest = ActivationRequest::query()
            ->where('request_id', $requestId)
            ->where('device_fingerprint', $fingerprint)
            ->with(['serialKey.customer'])
            ->first();

        if (! $activationRequest) {
            return response()->json(['message' => 'Activation request not found.'], 404);
        }

        if ($activationRequest->status === 'approved') {
            try {
                $certificate = $this->licenses->certificateFor($activationRequest);
            } catch (LicenseException $e) {
                $status = $activationRequest->serialKey?->blockedReason()
                    ?? ($e->getMessage() === 'License has been revoked.' ? 'revoked' : 'invalid');

                return response()->json([
                    'api_version' => LicenseService::CERT_VERSION,
                    'status' => $status,
                    'message' => $e->getMessage(),
                ]);
            }

            $customer = $activationRequest->serialKey->customer;

            return response()->json([
                'api_version' => LicenseService::CERT_VERSION,
                'status' => 'approved',
                'customer_name' => $customer->name,
                'server_url' => $certificate->server_url ?: null,
                'api_url' => $certificate->api_url ?: null,
                'certificate' => $this->licenses->freshCertificate($certificate),
            ]);
        }

        if ($activationRequest->status === 'rejected') {
            return response()->json([
                'api_version' => LicenseService::CERT_VERSION,
                'status' => 'rejected',
                'message' => $activationRequest->rejection_reason ?? 'Your activation request has been rejected.',
            ]);
        }

        if ($activationRequest->status === 'revoked') {
            return response()->json([
                'api_version' => LicenseService::CERT_VERSION,
                'status' => 'revoked',
                'message' => 'License has been revoked.',
            ]);
        }

        return response()->json([
            'api_version' => LicenseService::CERT_VERSION,
            'status' => 'pending',
            'message' => 'Awaiting administrator approval.',
        ]);
    }

    public function validateLicense(Request $request)
    {
        $request->validate([
            'license_id' => 'required|string',
            'device_fingerprint' => 'required|string',
        ]);

        $certificate = ActivationCertificate::query()
            ->where('license_id', $request->license_id)
            ->where('device_fingerprint', $request->device_fingerprint)
            ->with('serialKey.customer')
            ->first();

        if (! $certificate) {
            return response()->json([
                'api_version' => LicenseService::CERT_VERSION,
                'status' => 'invalid',
                'message' => 'License not found or device mismatch.',
            ]);
        }

        if ($certificate->revoked_at !== null) {
            $this->logValidation($certificate->id, $request, 'revoked');

            return response()->json([
                'api_version' => LicenseService::CERT_VERSION,
                'status' => 'revoked',
                'message' => 'License has been revoked.',
            ]);
        }

        if ($reason = $certificate->serialKey->blockedReason()) {
            $this->logValidation($certificate->id, $request, $reason);

            return response()->json([
                'api_version' => LicenseService::CERT_VERSION,
                'status' => $reason,
                'message' => "Licence is {$reason}.",
            ]);
        }

        $this->logValidation($certificate->id, $request, 'valid');

        return response()->json([
            'api_version' => LicenseService::CERT_VERSION,
            'status' => 'active',
            'certificate' => $this->licenses->freshCertificate($certificate),
        ]);
    }

    private function logValidation($certId, Request $request, string $status): void
    {
        LicenseValidation::create([
            'activation_certificate_id' => $certId,
            'device_fingerprint' => $request->device_fingerprint,
            'validation_result' => $status,
            'ip_address' => $request->ip(),
            'validated_at' => now(),
        ]);
    }
}
