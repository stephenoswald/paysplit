<?php

namespace Tests\Feature;

use App\Models\CollectionAccount;
use App\Models\FinancialNotification;
use App\Models\SalaryPayment;
use App\Models\User;
use App\Services\Notifications\FinancialNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancialNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifications_are_idempotent_and_only_visible_to_their_owner(): void
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $other = User::factory()->create(['email_verified_at' => now()]);
        $account = CollectionAccount::query()->create([
            'user_id' => $owner->id,
            'provider' => 'paystack',
            'provider_customer_code' => 'CUS_notification',
            'currency' => 'NGN',
            'status' => 'active',
        ]);
        $payment = SalaryPayment::query()->create([
            'user_id' => $owner->id,
            'collection_account_id' => $account->id,
            'provider' => 'paystack',
            'provider_transaction_id' => 'notification-transaction',
            'provider_reference' => 'notification-reference',
            'amount_minor_units' => 12345,
            'currency' => 'NGN',
            'status' => 'confirmed',
            'provider_payload_hash' => hash('sha256', 'notification'),
            'confirmed_at' => now(),
        ]);

        $notifications = app(FinancialNotificationService::class);
        $notifications->salaryConfirmed($payment);
        $notifications->salaryConfirmed($payment);

        $notification = FinancialNotification::query()->sole();
        $this->assertSame('Salary payment confirmed', $notification->title);
        $this->assertStringContainsString('123.45 NGN', $notification->body);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/notification-preferences')
            ->assertOk()
            ->assertJsonPath('data.email.salary_confirmed', true)
            ->assertJsonPath('data.in_app.salary_confirmed', true);

        $this->patchJson('/api/v1/notification-preferences', [
            'email' => ['salary_confirmed' => false],
            'in_app' => ['salary_confirmed' => false],
        ])
            ->assertOk()
            ->assertJsonPath('data.email.salary_confirmed', false)
            ->assertJsonPath('data.in_app.salary_confirmed', false);

        $secondPayment = $payment->replicate();
        $secondPayment->uuid = null;
        $secondPayment->provider_transaction_id = 'notification-transaction-2';
        $secondPayment->provider_reference = 'notification-reference-2';
        $secondPayment->save();
        $notifications->salaryConfirmed($secondPayment);
        $this->assertDatabaseCount('financial_notifications', 1);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'salary_confirmed')
            ->assertJsonMissing(['email' => $owner->email]);

        $this->patchJson('/api/v1/notifications/'.$notification->uuid.'/read')
            ->assertOk()
            ->assertJsonPath('data.uuid', $notification->uuid);

        $this->actingAs($other, 'sanctum')
            ->patchJson('/api/v1/notifications/'.$notification->uuid.'/read')
            ->assertNotFound();
    }
}
