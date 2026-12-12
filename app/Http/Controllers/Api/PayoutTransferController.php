<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePayoutTransferRequest;
use App\Http\Resources\PayoutTransferResource;
use App\Services\Payments\PayoutLifecycleService;
use App\Support\MoneyAmount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PayoutTransferController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return PayoutTransferResource::collection(
            $request->user()->payoutTransfers()->with('beneficiary')->latest()->paginate(20),
        );
    }

    public function store(StorePayoutTransferRequest $request, PayoutLifecycleService $payouts): JsonResponse
    {
        $data = $request->validated();
        $beneficiary = $request->user()->beneficiaries()
            ->where('uuid', $data['beneficiary_uuid'])
            ->firstOrFail();

        $result = $payouts->requestPayout(
            $request->user(),
            $beneficiary,
            MoneyAmount::toMinorUnits($data['amount']),
            $data['idempotency_key'],
        );

        return (new PayoutTransferResource($result['transfer']->load('beneficiary')))
            ->response()
            ->setStatusCode($result['created'] ? 202 : 200);
    }

    public function show(Request $request, string $payout): PayoutTransferResource
    {
        $transfer = $request->user()->payoutTransfers()
            ->with('beneficiary')
            ->where('uuid', $payout)
            ->firstOrFail();

        return new PayoutTransferResource($transfer);
    }
}
