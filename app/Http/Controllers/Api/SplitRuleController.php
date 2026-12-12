<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSplitRuleRequest;
use App\Http\Requests\UpdateSplitRuleRequest;
use App\Http\Resources\SplitRuleResource;
use App\Models\SplitRule;
use App\Support\MoneyAmount;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SplitRuleController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return SplitRuleResource::collection($request->user()->splitRules()->with(['wallet', 'beneficiary'])->orderBy('priority')->orderBy('created_at')->paginate(20));
    }

    public function store(StoreSplitRuleRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = $request->user();
        $wallet = filled($data['wallet_uuid'] ?? null) ? $user->wallets()->where('uuid', $data['wallet_uuid'])->firstOrFail() : null;
        $beneficiary = filled($data['beneficiary_uuid'] ?? null) ? $user->beneficiaries()->where('uuid', $data['beneficiary_uuid'])->firstOrFail() : null;
        if ($wallet?->splitRule !== null || $beneficiary?->splitRule !== null) {
            throw ValidationException::withMessages(['destination' => 'A split rule already exists for this destination. Update the existing rule.']);
        }

        $fixed = $data['allocation_type'] === 'fixed';
        try {
            $rule = DB::transaction(fn (): SplitRule => $user->splitRules()->create([
                'wallet_id' => $wallet?->id, 'beneficiary_id' => $beneficiary?->id,
                'name' => $data['name'], 'priority' => (int) $data['priority'], 'status' => 'active',
                'allocation_type' => $data['allocation_type'],
                'amount_minor_units' => $fixed ? MoneyAmount::toMinorUnits($data['amount']) : null,
                'percentage_basis_points' => $fixed ? null : MoneyAmount::toBasisPoints($data['percentage']),
            ]));
        } catch (QueryException $exception) {
            if (! Str::contains(Str::lower($exception->getMessage()), ['unique constraint failed', 'duplicate entry', 'violates unique constraint'])) {
                throw $exception;
            }
            throw ValidationException::withMessages(['destination' => 'A split rule already exists for this destination.']);
        }

        return (new SplitRuleResource($rule->load(['wallet', 'beneficiary'])))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $splitRule): SplitRuleResource
    {
        return new SplitRuleResource($request->user()->splitRules()->with(['wallet', 'beneficiary'])->where('uuid', $splitRule)->firstOrFail());
    }

    public function update(UpdateSplitRuleRequest $request, string $splitRule): SplitRuleResource
    {
        $rule = $request->user()->splitRules()->where('uuid', $splitRule)->firstOrFail();
        $data = $request->validated();
        $fixed = $data['allocation_type'] === 'fixed';
        $rule->update([
            'name' => $data['name'], 'priority' => (int) $data['priority'],
            'status' => $data['status'] ?? $rule->status, 'allocation_type' => $data['allocation_type'],
            'amount_minor_units' => $fixed ? MoneyAmount::toMinorUnits($data['amount']) : null,
            'percentage_basis_points' => $fixed ? null : MoneyAmount::toBasisPoints($data['percentage']),
        ]);

        return new SplitRuleResource($rule->fresh()->load(['wallet', 'beneficiary']));
    }

    public function destroy(Request $request, string $splitRule): JsonResponse
    {
        $rule = $request->user()->splitRules()->where('uuid', $splitRule)->firstOrFail();
        $rule->delete();

        return response()->json(['message' => 'Split rule deleted.']);
    }
}
