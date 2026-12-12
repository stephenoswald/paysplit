<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\BeneficiaryResource;
use App\Http\Resources\FinancialNotificationResource;
use App\Http\Resources\PayoutTransferResource;
use App\Http\Resources\SalaryPaymentResource;
use App\Http\Resources\SplitExecutionResource;
use App\Http\Resources\SplitRuleResource;
use App\Http\Resources\WalletResource;
use App\Models\LedgerAccount;
use App\Services\Ledger\LedgerPostingService;
use App\Support\MoneyAmount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class FinancialActivityController extends Controller
{
    public function collectionAccount(Request $request): JsonResponse
    {
        $account = $request->user()->collectionAccounts()->latest('id')->first();

        if ($account === null) {
            return response()->json(['message' => 'No collection account has been started.'], 404);
        }

        $number = $account->account_number;

        return response()->json(['data' => [
            'uuid' => $account->uuid,
            'provider' => $account->provider,
            'status' => $account->status,
            'identity_status' => $account->identity_validation_status,
            'identity_confirmation_source' => $account->identity_confirmation_source,
            'identity_confirmed_at' => $account->identity_confirmed_at?->toISOString(),
            'currency' => $account->currency,
            'bank' => $account->bank_name,
            'account_name' => $account->account_name,
            'account_number' => is_string($number) ? '••••'.substr($number, -4) : null,
            'assigned_at' => $account->assigned_at?->toISOString(),
        ]]);
    }

    public function salaryPayments(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'max:32'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'search' => ['sometimes', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $query = $request->user()->salaryPayments();
        $this->applyHistoryFilters($query, $filters, 'paid_at');

        return SalaryPaymentResource::collection(
            $query->latest('paid_at')->latest('id')->paginate($filters['per_page'] ?? 20),
        );
    }

    public function showSalaryPayment(Request $request, string $salaryPayment): JsonResponse
    {
        $payment = $request->user()->salaryPayments()->where('uuid', $salaryPayment)->firstOrFail();

        return (new SalaryPaymentResource($payment->load('splitExecution.allocations')))->response();
    }

    public function salaryPaymentReceipt(Request $request, string $salaryPayment): JsonResponse
    {
        $payment = $request->user()->salaryPayments()->with('splitExecution')
            ->where('uuid', $salaryPayment)->firstOrFail();
        $filename = 'paysplit-receipt-'.$payment->uuid.'.json';

        return (new SalaryPaymentResource($payment))->response()
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"');
    }

    public function splitExecutions(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'max:32'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'search' => ['sometimes', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $query = $request->user()->splitExecutions()->with(['salaryPayment', 'allocations']);
        $this->applyHistoryFilters($query, $filters, 'executed_at');
        if (isset($filters['search'])) {
            $search = $filters['search'];
            $query->whereHas('salaryPayment', fn ($payments) => $payments
                ->where('provider_reference', 'like', '%'.$search.'%'));
        }

        return SplitExecutionResource::collection(
            $query->latest('executed_at')->latest('id')->paginate($filters['per_page'] ?? 20),
        );
    }

    public function showSplitExecution(Request $request, string $splitExecution): JsonResponse
    {
        $execution = $request->user()->splitExecutions()->with(['salaryPayment', 'allocations'])
            ->where('uuid', $splitExecution)->firstOrFail();

        return (new SplitExecutionResource($execution))->response();
    }

    public function dashboardSummary(Request $request, LedgerPostingService $ledger): JsonResponse
    {
        $user = $request->user();
        $start = now()->startOfMonth();
        $end = now()->endOfMonth();
        $expectedDate = null;
        if ($user->expected_salary_day !== null) {
            $candidate = now()->startOfMonth()->day(min((int) $user->expected_salary_day, now()->daysInMonth));
            if ($candidate->isBefore(now()->startOfDay())) {
                $nextMonth = now()->addMonthNoOverflow()->startOfMonth();
                $candidate = $nextMonth->day(min((int) $user->expected_salary_day, $nextMonth->daysInMonth));
            }
            $expectedDate = $candidate->toDateString();
        }
        $payments = $user->salaryPayments()->where('status', 'confirmed');
        $executions = $user->splitExecutions();
        $accounts = LedgerAccount::query()->where('user_id', $user->id)->where(function ($query): void {
            $query->where('account_key', 'like', 'wallet:%:balance:NGN')
                ->orWhere('account_key', 'like', 'beneficiary:%:payable:NGN');
        })->get();
        $walletBalance = 0;
        $beneficiaryPayableBalance = 0;
        foreach ($accounts as $account) {
            if (str_starts_with($account->account_key, 'wallet:')) {
                $walletBalance += $ledger->balanceMinor($account);
            } else {
                $beneficiaryPayableBalance += $ledger->balanceMinor($account);
            }
        }

        return response()->json(['data' => [
            'currency' => 'NGN',
            'expected_salary_day' => $user->expected_salary_day,
            'next_expected_salary_date' => $expectedDate,
            'balances' => [
                'wallets' => MoneyAmount::formatMinorUnits($walletBalance),
                'beneficiary_payables' => MoneyAmount::formatMinorUnits($beneficiaryPayableBalance),
            ],
            'month_to_date' => [
                'confirmed_salary_received' => MoneyAmount::formatMinorUnits((int) (clone $payments)->whereBetween('paid_at', [$start, $end])->sum('amount_minor_units')),
                'allocated_to_wallets_and_beneficiaries' => MoneyAmount::formatMinorUnits((int) (clone $executions)->whereBetween('executed_at', [$start, $end])->sum('total_allocated_minor')),
            ],
            'recent_salary_payments' => SalaryPaymentResource::collection(
                (clone $payments)->latest('paid_at')->latest('id')->limit(5)->get(),
            ),
            'recent_split_executions' => SplitExecutionResource::collection(
                (clone $executions)->with(['salaryPayment', 'allocations'])->latest('executed_at')->latest('id')->limit(5)->get(),
            ),
        ]]);
    }

    public function statementCsv(Request $request)
    {
        $filters = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);
        $user = $request->user();
        $payments = $user->salaryPayments()->with('splitExecution')
            ->where('status', 'confirmed')->whereDate('paid_at', '>=', $filters['from'])
            ->whereDate('paid_at', '<=', $filters['to'])->orderBy('paid_at')->get();
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['type', 'reference', 'date', 'salary_received', 'allocated', 'remaining', 'currency', 'status'], ',', '"', '');
        $receivedTotal = 0;
        $allocatedTotal = 0;
        $remainingTotal = 0;
        foreach ($payments as $payment) {
            $execution = $payment->splitExecution;
            $receivedTotal += $payment->amount_minor_units;
            $allocated = $execution?->total_allocated_minor ?? 0;
            $remaining = $execution?->remaining_minor ?? $payment->amount_minor_units;
            $allocatedTotal += $allocated;
            $remainingTotal += $remaining;
            fputcsv($stream, [
                'salary_payment', $payment->provider_reference, $payment->paid_at?->toISOString(),
                MoneyAmount::formatMinorUnits($payment->amount_minor_units),
                MoneyAmount::formatMinorUnits($allocated), MoneyAmount::formatMinorUnits($remaining),
                $payment->currency, $payment->status,
            ], ',', '"', '');
        }
        fputcsv($stream, [
            'period_total', '', '', MoneyAmount::formatMinorUnits($receivedTotal),
            MoneyAmount::formatMinorUnits($allocatedTotal), MoneyAmount::formatMinorUnits($remainingTotal), 'NGN', 'reconciled',
        ], ',', '"', '');
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="paysplit-statement-'.$filters['from'].'-'.$filters['to'].'.csv"',
        ]);
    }

    public function dataExport(Request $request): JsonResponse
    {
        $user = $request->user();
        $account = $user->collectionAccounts()->latest('id')->first();
        $payload = [
            'exported_at' => now()->toISOString(),
            'notification_preferences' => $user->notification_preferences,
            'profile' => [
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'email_verified' => $user->hasVerifiedEmail(),
                'country_code' => $user->country_code,
                'phone_number' => $user->phone_number,
                'expected_salary_day' => $user->expected_salary_day,
            ],
            'wallets' => $user->wallets()->with('splitRule')->get()
                ->map(fn ($wallet): array => (new WalletResource($wallet))->resolve($request))->all(),
            'beneficiaries' => $user->beneficiaries()->with('splitRule')->get()
                ->map(fn ($beneficiary): array => (new BeneficiaryResource($beneficiary))->resolve($request))->all(),
            'split_rules' => $user->splitRules()->with(['wallet', 'beneficiary'])->get()
                ->map(fn ($rule): array => (new SplitRuleResource($rule))->resolve($request))->all(),
            'collection_account' => $account === null ? null : [
                'provider' => $account->provider,
                'status' => $account->status,
                'identity_status' => $account->identity_validation_status,
                'identity_confirmation_source' => $account->identity_confirmation_source,
                'identity_confirmed_at' => $account->identity_confirmed_at?->toISOString(),
                'currency' => $account->currency,
                'bank' => $account->bank_name,
                'account_name' => $account->account_name,
                'account_number' => is_string($account->account_number) ? '••••'.substr($account->account_number, -4) : null,
                'assigned_at' => $account->assigned_at?->toISOString(),
            ],
            'salary_payments' => $user->salaryPayments()->with('splitExecution')->get()
                ->map(fn ($payment): array => (new SalaryPaymentResource($payment))->resolve($request))->all(),
            'split_executions' => $user->splitExecutions()->with(['salaryPayment', 'allocations'])->get()
                ->map(fn ($execution): array => (new SplitExecutionResource($execution))->resolve($request))->all(),
            'payout_transfers' => $user->payoutTransfers()->with('beneficiary')->get()
                ->map(fn ($transfer): array => (new PayoutTransferResource($transfer))->resolve($request))->all(),
            'notifications' => $user->financialNotifications()->get()
                ->map(fn ($notification): array => (new FinancialNotificationResource($notification))->resolve($request))->all(),
        ];

        return response()->json(['data' => $payload])->header(
            'Content-Disposition',
            'attachment; filename="paysplit-data-export-'.now()->toDateString().'.json"',
        );
    }

    private function applyHistoryFilters($query, array $filters, string $dateColumn): void
    {
        $query->when(isset($filters['status']), fn ($builder) => $builder->where('status', $filters['status']))
            ->when(isset($filters['from']), fn ($builder) => $builder->whereDate($dateColumn, '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($builder) => $builder->whereDate($dateColumn, '<=', $filters['to']))
            ->when(isset($filters['search']) && $dateColumn === 'paid_at', function ($builder) use ($filters): void {
                $search = $filters['search'];
                $builder->where(fn ($nested) => $nested->where('provider_reference', 'like', '%'.$search.'%')
                    ->orWhere('provider_transaction_id', 'like', '%'.$search.'%'));
            });
    }

    public function walletBalance(Request $request, string $wallet, LedgerPostingService $ledger): JsonResponse
    {
        $wallet = $request->user()->wallets()->where('uuid', $wallet)->firstOrFail();
        $balance = $this->balance($ledger, 'wallet:'.$wallet->id.':balance:NGN', $request->user()->id);

        return response()->json(['data' => [
            'wallet_uuid' => $wallet->uuid,
            'balance' => $this->format($balance),
            'currency' => 'NGN',
        ]]);
    }

    public function beneficiaryBalance(Request $request, string $beneficiary, LedgerPostingService $ledger): JsonResponse
    {
        $beneficiary = $request->user()->beneficiaries()->where('uuid', $beneficiary)->firstOrFail();
        $payable = $this->balance($ledger, 'beneficiary:'.$beneficiary->id.':payable:NGN', $request->user()->id);
        $inFlight = $this->balance($ledger, 'beneficiary:'.$beneficiary->id.':payout_in_flight:NGN', $request->user()->id);
        $reserved = (int) $beneficiary->payoutTransfers()
            ->where(function ($query): void {
                $query->whereIn('status', ['pending', 'unknown'])
                    ->orWhere(function ($processing): void {
                        $processing->where('status', 'processing')->whereNull('in_flight_posted_at');
                    });
            })
            ->sum('amount_minor_units');

        return response()->json(['data' => [
            'beneficiary_uuid' => $beneficiary->uuid,
            'payable_balance' => $this->format($payable),
            'payout_in_flight' => $this->format($inFlight),
            'reserved_for_payout' => MoneyAmount::formatMinorUnits($reserved),
            'available_to_payout' => MoneyAmount::formatMinorUnits(max(0, $payable - $reserved)),
            'currency' => 'NGN',
        ]]);
    }

    private function balance(LedgerPostingService $ledger, string $accountKey, int $userId): int
    {
        $account = LedgerAccount::query()
            ->where('account_key', $accountKey)
            ->where('user_id', $userId)
            ->first();

        return $account === null ? 0 : $ledger->balanceMinor($account);
    }

    private function format(int $amount): string
    {
        $sign = $amount < 0 ? '-' : '';

        return $sign.MoneyAmount::formatMinorUnits(abs($amount));
    }
}
