<?php

namespace App\Console\Commands;

use App\Exceptions\LicenseException;
use App\Models\ActivationRequest;
use App\Services\LicenseService;
use Illuminate\Console\Command;

class ApproveActivation extends Command
{
    protected $signature = 'activation:approve {request_id}';

    protected $description = 'Approve an activation request and generate a certificate';

    public function handle(LicenseService $licenses): int
    {
        $requestId = $this->argument('request_id');
        $request = ActivationRequest::where('request_id', $requestId)->first();

        if (! $request) {
            $this->error("Request {$requestId} not found.");

            return 1;
        }

        if ($request->status === 'approved') {
            $this->warn("Request {$requestId} is already approved.");

            return 0;
        }

        try {
            $licenses->approve($request);
        } catch (LicenseException $e) {
            $this->error($e->getMessage());

            return 1;
        } catch (\Exception $e) {
            $this->error('Failed to sign certificate: '.$e->getMessage());

            return 1;
        }

        $this->info("Activation request {$requestId} approved and certificate generated.");

        return 0;
    }
}
