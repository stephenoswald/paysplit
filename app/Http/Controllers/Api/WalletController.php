<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreWalletRequest;
use App\Http\Requests\UpdateWalletRequest;
use App\Http\Resources\WalletResource;
use App\Support\MoneyAmount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class WalletController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return WalletResource::collection($request->user()->wallets()->with('splitRule')->latest()->paginate(20));
    }

    public function store(StoreWalletRequest $request): JsonResponse
    {
        $data = $request->validated();
        $wallet = $request->user()->wallets()->create([
            'name' => $data['name'], 'category' => $data['category'],
            'description' => $data['description'] ?? null,
            'target_amount_minor' => filled($data['target_amount'] ?? null) ? MoneyAmount::toMinorUnits($data['target_amount']) : null,
            'currency_code' => 'NGN',
        ]);

        return (new WalletResource($wallet))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $wallet): WalletResource
    {
        return new WalletResource($request->user()->wallets()->with('splitRule')->where('uuid', $wallet)->firstOrFail());
    }

    public function update(UpdateWalletRequest $request, string $wallet): WalletResource
    {
        $wallet = $request->user()->wallets()->where('uuid', $wallet)->firstOrFail();
        $data = $request->validated();
        $wallet->update([
            'name' => $data['name'], 'category' => $data['category'],
            'description' => $data['description'] ?? null,
            'target_amount_minor' => filled($data['target_amount'] ?? null) ? MoneyAmount::toMinorUnits($data['target_amount']) : null,
        ]);

        return new WalletResource($wallet->fresh());
    }

    public function destroy(Request $request, string $wallet): JsonResponse
    {
        $wallet = $request->user()->wallets()->where('uuid', $wallet)->firstOrFail();
        $wallet->splitRule()->update(['status' => 'paused']);
        $wallet->delete();

        return response()->json(['message' => 'Wallet archived.']);
    }
}
