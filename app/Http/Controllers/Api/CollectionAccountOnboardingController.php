<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Collections\CollectionAccountProvider;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCollectionAccountOnboardingRequest;
use App\Models\CollectionOnboardingAttempt;
use App\Services\Collections\CollectionAccountOnboardingService;
use Illuminate\Http\JsonResponse;

class CollectionAccountOnboardingController extends Controller
{
    public function notice(): JsonResponse
    {
        return response()->json(['data' => [
            'version' => config('services.paystack.identity_notice_version', 'test-identity-notice-v1'),
            'mode' => 'test',
            'purpose' => 'Submit identity details to Paystack Test mode for customer verification and sandbox DVA onboarding.',
            'shared_fields' => ['first_name', 'last_name', 'phone', 'bank_code', 'account_number', 'bvn'],
            'storage' => 'PaySplit does not store the submitted BVN or account number. Paystack handles data it receives under its own policies.',
            'warning' => 'Use only test data authorized for sandbox testing. Do not submit live credentials or unrelated identity data.',
            'consent_required' => true,
        ]]);
    }

    public function store(
        StoreCollectionAccountOnboardingRequest $request,
        CollectionAccountProvider $provider,
        CollectionAccountOnboardingService $onboarding,
    ): JsonResponse {
        $data = $request->validated();
        $result = $onboarding->begin(
            $request->user(),
            $data['idempotency_key'],
            [
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'phone' => $data['phone'],
                'account_number' => $data['account_number'],
                'bvn' => $data['bvn'],
                'bank_code' => $data['bank_code'],
            ],
            $provider,
        );

        /** @var CollectionOnboardingAttempt $attempt */
        $attempt = $result['attempt'];
        $account = $result['account'];

        return response()->json([
            'data' => [
                'status' => $attempt->status,
                'collection_account_uuid' => $account?->uuid,
                'collection_account_status' => $account?->status,
                'identity_notice_version' => $attempt->identity_notice_version,
                'identity_consent_at' => $attempt->identity_consent_at?->toISOString(),
            ],
        ], 202);
    }
}
