<?php

namespace App\Console\Commands;

use App\Contracts\Collections\CollectionAccountProvider;
use App\Models\CollectionAccount;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class CreatePaystackSandboxDva extends Command
{
    protected $signature = 'paystack:dva:sandbox
        {--email= : Optional unique synthetic email for the sandbox customer}';

    protected $description = 'Create a synthetic Paystack test customer and submit test identity validation for a test-bank DVA.';

    public function handle(CollectionAccountProvider $provider): int
    {
        $secret = (string) config('services.paystack.secret_key');

        if (app()->environment('production') || ! str_starts_with($secret, 'sk_test_')) {
            $this->components->error('Refusing to run: this command requires a non-production environment and an sk_test_ key.');

            return self::FAILURE;
        }

        $email = (string) ($this->option('email') ?: 'paysplit.dva.'.Str::lower(Str::random(10)).'@example.com');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! str_ends_with(strtolower($email), '@example.com')) {
            $this->components->error('Use a synthetic email address ending in @example.com.');

            return self::FAILURE;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->components->error('That synthetic email already exists locally. Use a new email.');

            return self::FAILURE;
        }

        $this->components->info('Using Paystack test mode. No live credentials or real customer identity data will be used.');
        $this->line('Synthetic fixture: Uchenna Okoro, +2348100000000, email '.$email);
        $this->line('Synthetic Paystack Test-mode identity data will be submitted for validation; sensitive test values will not be printed.');

        try {
            $customerResponse = $provider->createCustomer([
                'email' => $email,
                'first_name' => 'Uchenna',
                'last_name' => 'Okoro',
                'phone' => '+2348100000000',
            ]);

            $customer = $customerResponse['data'] ?? [];
            $customerCode = $customer['customer_code'] ?? null;
            $customerId = $customer['id'] ?? null;

            if (! is_string($customerCode) || ! preg_match('/^CUS_[A-Za-z0-9]+$/', $customerCode)) {
                throw new RuntimeException('Paystack customer creation response did not contain a valid customer code.');
            }

            $user = User::factory()->create([
                'name' => 'PaySplit Sandbox Customer',
                'email' => $email,
            ]);

            $collectionAccount = CollectionAccount::query()->create([
                'user_id' => $user->id,
                'provider' => 'paystack',
                'provider_customer_id' => is_numeric($customerId) ? (int) $customerId : null,
                'provider_customer_code' => $customerCode,
                'currency' => 'NGN',
                'status' => 'pending_identity_validation',
                'identity_validation_status' => 'pending',
            ]);

            $validation = $provider->validateCustomerIdentification($customerCode, [
                'country' => 'NG',
                'type' => 'bank_account',
                'account_number' => '0111111111',
                'bvn' => '22222222222',
                'bank_code' => '007',
                'first_name' => 'Uchenna',
                'last_name' => 'Okoro',
            ]);

            DB::transaction(function () use ($collectionAccount): void {
                $collectionAccount->refresh()->update([
                    'identity_validation_status' => 'submitted',
                    'status' => 'pending_identity_validation',
                ]);
            });

            $this->components->success('Paystack test customer created and identity validation submitted.');
            $this->line('Local user ID: '.$user->id);
            $this->line('Paystack customer code: '.$customerCode);
            $this->line('Collection account record ID: '.$collectionAccount->id);
            $this->line('Provider response: '.($validation['message'] ?? 'accepted'));
            $this->line('Next: receive customeridentification.success; the webhook worker will assign the test-bank DVA.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error('Sandbox onboarding stopped: '.$exception->getMessage());

            return self::FAILURE;
        }
    }
}
