<?php

namespace Tests\Feature;

use App\Models\SplitRule;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class ApiV1Test extends TestCase
{
    use RefreshDatabase;

    public function test_registration_creates_user_and_personal_access_token_and_sends_verification(): void
    {
        Notification::fake();
        $response = $this->postJson('/api/v1/auth/register', [
            'first_name' => 'Ada', 'last_name' => 'Okafor', 'email' => 'ADA@example.com',
            'password' => 'StrongPassword123!', 'password_confirmation' => 'StrongPassword123!',
        ]);
        $response->assertCreated()->assertJsonPath('data.user.email', 'ada@example.com')
            ->assertJsonPath('data.user.email_verified', false)->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonStructure(['data' => ['token_expires_at']]);
        $user = User::where('email', 'ada@example.com')->firstOrFail();
        $this->assertDatabaseCount('personal_access_tokens', 1);
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_unverified_user_cannot_login_but_can_verify_from_signed_link(): void
    {
        $user = User::factory()->unverified()->create();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertForbidden()->assertJsonPath('code', 'email_not_verified');
        $url = URL::temporarySignedRoute('api.v1.verification.verify', now()->addMinutes(30), [
            'id' => $user->id, 'hash' => sha1($user->getEmailForVerification()),
        ]);
        $this->getJson($url)->assertOk();
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_signed_verification_link_rejects_invalid_signature(): void
    {
        $user = User::factory()->unverified()->create();
        $this->getJson('/api/v1/email/verify/'.$user->id.'/'.sha1($user->getEmailForVerification()))
            ->assertForbidden();
    }

    public function test_unverified_token_cannot_access_customer_resources(): void
    {
        $user = User::factory()->unverified()->create();
        $this->withToken($user->createToken('test')->plainTextToken)->getJson('/api/v1/wallets')->assertForbidden();
    }

    public function test_verified_token_can_create_and_list_owned_wallets(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;
        $this->withToken($token)->postJson('/api/v1/wallets', [
            'name' => 'Emergency fund', 'category' => 'savings', 'target_amount' => '1250.75',
        ])->assertCreated()->assertJsonPath('data.name', 'Emergency fund')
            ->assertJsonPath('data.target_amount', '1250.75')->assertJsonPath('data.currency', 'NGN');
        $this->withToken($token)->getJson('/api/v1/wallets')->assertOk()->assertJsonPath('data.0.name', 'Emergency fund');
    }

    public function test_user_cannot_read_another_users_wallet(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $wallet = Wallet::factory()->for($owner)->create();
        $this->withToken($other->createToken('test')->plainTextToken)->getJson('/api/v1/wallets/'.$wallet->uuid)->assertNotFound();
    }

    public function test_beneficiary_api_never_returns_full_account_number(): void
    {
        $user = User::factory()->create();
        $this->withToken($user->createToken('test')->plainTextToken)
            ->postJson('/api/v1/beneficiaries', [
                'name' => 'Rent', 'category' => 'housing', 'bank_name' => 'Example Bank',
                'account_number' => '0123456789', 'account_name' => 'Ada Okafor',
            ])->assertCreated()->assertJsonPath('data.account_number', '••••6789')
            ->assertJsonMissing(['account_number' => '0123456789']);
    }

    public function test_split_rule_api_creates_and_updates_fixed_allocation(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->for($user)->create();
        $token = $user->createToken('test')->plainTextToken;

        $created = $this->withToken($token)->postJson('/api/v1/split-rules', [
            'name' => 'Emergency allocation', 'wallet_uuid' => $wallet->uuid,
            'allocation_type' => 'fixed', 'amount' => '150.25', 'priority' => 1,
        ])->assertCreated()->assertJsonPath('data.allocation.amount', '150.25')
            ->assertJsonPath('data.destination.id', $wallet->uuid);

        $rule = SplitRule::query()->firstOrFail();
        $this->withToken($token)->putJson('/api/v1/split-rules/'.$rule->uuid, [
            'name' => 'Emergency percentage', 'allocation_type' => 'percentage',
            'percentage' => '12.50', 'priority' => 2, 'status' => 'paused',
        ])->assertOk()->assertJsonPath('data.allocation.percentage', '12.50')
            ->assertJsonPath('data.status', 'paused');

        $this->assertNull($rule->fresh()->amount_minor_units);
        $this->assertSame(1250, $rule->fresh()->percentage_basis_points);
    }

    public function test_split_rule_cannot_be_created_for_another_users_wallet(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $wallet = Wallet::factory()->for($owner)->create();
        $this->withToken($other->createToken('test')->plainTextToken)
            ->postJson('/api/v1/split-rules', [
                'name' => 'Unauthorized', 'wallet_uuid' => $wallet->uuid,
                'allocation_type' => 'fixed', 'amount' => '100.00', 'priority' => 1,
            ])->assertUnprocessable();
        $this->assertDatabaseCount('split_rules', 0);
    }

    public function test_password_reset_api_uses_generic_response_and_revokes_existing_tokens(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $token = $user->createToken('old-device');
        $this->postJson('/api/v1/auth/password/forgot', ['email' => strtoupper($user->email)])
            ->assertOk()->assertJsonPath('message', 'If an account matches that email address, a password reset link has been sent.');
        Notification::assertSentTo($user, ResetPassword::class);

        $resetToken = Password::createToken($user);
        $this->postJson('/api/v1/auth/password/reset', [
            'token' => $resetToken, 'email' => $user->email,
            'password' => 'NewStrongPassword123!', 'password_confirmation' => 'NewStrongPassword123!',
        ])->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
    }

    public function test_logout_revokes_only_the_current_token(): void
    {
        $user = User::factory()->create();
        $first = $user->createToken('first');
        $second = $user->createToken('second');
        $this->withToken($first->plainTextToken)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $first->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $second->accessToken->id]);
    }

    public function test_unauthenticated_client_cannot_access_customer_resources(): void
    {
        $this->getJson('/api/v1/wallets')->assertUnauthorized();
    }

    public function test_personal_access_tokens_expire_after_configured_lifetime(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('expiring')->plainTextToken;

        $this->travel(31)->days();

        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }
}
