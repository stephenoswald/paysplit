<?php

namespace App\Jobs;

use App\Models\SalaryPayment;
use App\Services\Splits\ExecuteSalarySplit;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ExecuteSalarySplitJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [10, 30, 60, 180];

    public function __construct(public readonly int $salaryPaymentId)
    {
        $this->onQueue('splits');
    }

    public function handle(ExecuteSalarySplit $splitter): void
    {
        $payment = SalaryPayment::query()->findOrFail($this->salaryPaymentId);
        $splitter->execute($payment);
    }
}
