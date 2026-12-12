<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Payments\TransferProvider;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBeneficiaryRequest;
use App\Http\Requests\UpdateBeneficiaryRequest;
use App\Http\Resources\BeneficiaryResource;
use App\Models\Beneficiary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class BeneficiaryController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return BeneficiaryResource::collection($request->user()->beneficiaries()->with('splitRule')->latest()->paginate(20));
    }

    public function store(StoreBeneficiaryRequest $request): JsonResponse
    {
        $data = $request->validated();
        $number = $data['account_number'];
        $beneficiary = $request->user()->beneficiaries()->create([
            'name' => $data['name'], 'category' => $data['category'],
            'bank_name' => $data['bank_name'], 'bank_code' => $data['bank_code'] ?? null,
            'account_number' => $number, 'account_number_last4' => substr($number, -4),
            'account_name' => null, 'narration' => $data['narration'] ?? null,
            'verification_status' => 'not_verified', 'status' => 'active',
        ]);

        return (new BeneficiaryResource($beneficiary))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $beneficiary): BeneficiaryResource
    {
        return new BeneficiaryResource($request->user()->beneficiaries()->with('splitRule')->where('uuid', $beneficiary)->firstOrFail());
    }

    public function update(UpdateBeneficiaryRequest $request, string $beneficiary): BeneficiaryResource
    {
        $beneficiary = $request->user()->beneficiaries()->where('uuid', $beneficiary)->firstOrFail();
        $data = $request->validated();
        $number = $data['account_number'];
        $beneficiary->update([
            'name' => $data['name'], 'category' => $data['category'],
            'bank_name' => $data['bank_name'], 'bank_code' => $data['bank_code'] ?? null,
            'account_number' => $number, 'account_number_last4' => substr($number, -4),
            'account_name' => null, 'paystack_recipient_code' => null,
            'bank_account_verified_at' => null, 'recipient_created_at' => null,
            'verification_status' => 'not_verified',
        ]);

        return new BeneficiaryResource($beneficiary->fresh());
    }

    public function resolve(Request $request, string $beneficiary, TransferProvider $provider): JsonResponse
    {
        $account = $request->user()->beneficiaries()->where('uuid', $beneficiary)->firstOrFail();

        if (! is_string($account->bank_code) || ! preg_match('/^[A-Za-z0-9_-]{2,20}$/', $account->bank_code)
            || ! is_string($account->account_number) || ! preg_match('/^[0-9]{10}$/', $account->account_number)) {
            return response()->json(['message' => 'Enter a valid Nigerian bank and ten-digit account number first.'], 422);
        }

        if ($account->verification_status === 'verified'
            && $account->bank_account_verified_at !== null
            && $account->recipient_created_at !== null
            && $account->paystack_recipient_code !== null) {
            return (new BeneficiaryResource($account))->response();
        }

        $requestedAccountNumber = $account->account_number;
        $requestedBankCode = $account->bank_code;

        try {
            $resolved = $provider->resolveBankAccount($requestedAccountNumber, $requestedBankCode);
            $resolvedData = $resolved['data'] ?? [];
            $accountName = $resolvedData['account_name'] ?? null;

            if (($resolved['status'] ?? false) !== true
                || ! hash_equals($requestedAccountNumber, (string) ($resolvedData['account_number'] ?? ''))
                || ! is_string($accountName) || trim($accountName) === '') {
                throw new RuntimeException('Paystack did not confirm the requested bank account.');
            }

            $recipient = $provider->createRecipient([
                'name' => trim($accountName),
                'account_number' => $requestedAccountNumber,
                'bank_code' => $requestedBankCode,
                'currency' => 'NGN',
            ]);
            $recipientData = $recipient['data'] ?? [];
            $details = is_array($recipientData['details'] ?? null) ? $recipientData['details'] : [];

            if (($recipient['status'] ?? false) !== true
                || ! is_string($recipientData['recipient_code'] ?? null)
                || ! preg_match('/^RCP_[A-Za-z0-9]+$/', $recipientData['recipient_code'])
                || ! hash_equals($requestedAccountNumber, (string) ($details['account_number'] ?? ''))
                || ! hash_equals($requestedBankCode, (string) ($details['bank_code'] ?? ''))) {
                throw new RuntimeException('Paystack did not confirm recipient details.');
            }

            $account = DB::transaction(function () use ($account, $requestedAccountNumber, $requestedBankCode, $accountName, $recipientData): Beneficiary {
                $locked = Beneficiary::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

                if (! hash_equals($requestedAccountNumber, (string) $locked->account_number)
                    || ! hash_equals($requestedBankCode, (string) $locked->bank_code)) {
                    abort(409, 'Beneficiary bank details changed while verification was in progress. Retry verification.');
                }

                $locked->forceFill([
                    'account_name' => trim($accountName),
                    'verification_status' => 'verified',
                    'bank_account_verified_at' => now(),
                    'paystack_recipient_code' => $recipientData['recipient_code'],
                    'recipient_created_at' => now(),
                ])->save();

                return $locked;
            });
        } catch (Throwable $exception) {
            if ($exception instanceof HttpExceptionInterface) {
                throw $exception;
            }

            report($exception);

            return response()->json(['message' => 'We could not verify this bank account with Paystack. Try again later.'], 503);
        }

        return (new BeneficiaryResource($account))->response();
    }

    public function destroy(Request $request, string $beneficiary): JsonResponse
    {
        $beneficiary = $request->user()->beneficiaries()->where('uuid', $beneficiary)->firstOrFail();
        $beneficiary->splitRule()->update(['status' => 'paused']);
        $beneficiary->delete();

        return response()->json(['message' => 'Beneficiary archived.']);
    }
}
