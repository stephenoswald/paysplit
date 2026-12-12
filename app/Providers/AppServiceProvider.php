<?php

namespace App\Providers;

use App\Contracts\Collections\CollectionAccountProvider;
use App\Contracts\Payments\PaymentGateway;
use App\Contracts\Payments\TransferProvider;
use App\Contracts\Verification\VerificationProvider;
use App\Services\Collections\PaystackCollectionAccountProvider;
use App\Services\Payments\PaystackPaymentGateway;
use App\Services\Payments\PaystackTransferProvider;
use App\Services\Verification\MockVerificationProvider;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PaymentGateway::class, PaystackPaymentGateway::class);
        $this->app->singleton(TransferProvider::class, PaystackTransferProvider::class);
        $this->app->singleton(CollectionAccountProvider::class, PaystackCollectionAccountProvider::class);

        $this->app->singleton(VerificationProvider::class, function (): VerificationProvider {
            $driver = (string) config('services.kyc.driver');

            if ($driver === 'mock') {
                if (app()->environment('production')) {
                    throw new RuntimeException('KYC_DRIVER=mock is prohibited in production.');
                }

                return new MockVerificationProvider;
            }

            throw new RuntimeException("Unsupported KYC provider driver [{$driver}]. No real KYC adapter is enabled.");
        });
    }

    public function boot(): void
    {
        VerifyEmail::createUrlUsing(function ($notifiable): string {
            return URL::temporarySignedRoute(
                'api.v1.verification.verify',
                now()->addMinutes(60),
                [
                    'id' => $notifiable->getKey(),
                    'hash' => sha1($notifiable->getEmailForVerification()),
                ]
            );
        });

        RateLimiter::for('login', function (Request $request): Limit {
            $email = $request->input('email');
            $key = Str::transliterate((is_string($email) ? Str::lower($email) : '').'|'.$request->ip());

            return Limit::perMinute(5)->by($key);
        });

        RateLimiter::for('verification', function (Request $request): Limit {
            $key = (string) $request->user()?->getAuthIdentifier().'|'.$request->ip();

            return Limit::perMinute(6)->by($key);
        });

        RateLimiter::for('password-reset', function (Request $request): Limit {
            $email = $request->input('email');
            $key = Str::transliterate((is_string($email) ? Str::lower($email) : '').'|'.$request->ip());

            return Limit::perMinute(3)->by($key);
        });
    }
}
