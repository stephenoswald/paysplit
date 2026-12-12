<?php

namespace Tests\Unit;

use App\Services\Collections\PaystackCollectionAccountProvider;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class PaystackCollectionAccountProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.paystack.secret_key' => 'sk_test_collections',
            'services.paystack.base_url' => 'https://api.paystack.co',
        ]);
    }

    public function test_it_creates_a_paystack_customer_using_sandbox_credentials(): void
    {
        Http::fake([
            'api.paystack.co/customer' => Http::response([
                'status' => true,
                'data' => ['customer_code' => 'CUS_test123'],
            ]),
        ]);

        $result = app(PaystackCollectionAccountProvider::class)->createCustomer([
            'email' => 'customer@example.test',
            'first_name' => 'Uchenna',
            'last_name' => 'Okoro',
            'phone' => '+2348100000000',
        ]);

        $this->assertSame('CUS_test123', $result['data']['customer_code']);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.paystack.co/customer'
            && $request->hasHeader('Authorization', 'Bearer sk_test_collections')
            && $request['email'] === 'customer@example.test'
            && $request['phone'] === '+2348100000000');
    }

    public function test_it_submits_an_eleven_digit_bvn_for_customer_validation(): void
    {
        Http::fake([
            'api.paystack.co/customer/CUS_test123/identification' => Http::response([
                'status' => true,
                'message' => 'Customer identification submitted',
            ]),
        ]);

        $result = app(PaystackCollectionAccountProvider::class)->validateCustomerIdentification('CUS_test123', [
            'country' => 'NG',
            'type' => 'bank_account',
            'account_number' => '0111111111',
            'bvn' => '12345678901',
            'bank_code' => '007',
            'first_name' => 'Uchenna',
            'last_name' => 'Okoro',
        ]);

        $this->assertTrue($result['status']);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/customer/CUS_test123/identification')
            && $request['account_number'] === '0111111111'
            && $request['bvn'] === '12345678901'
            && $request['bank_code'] === '007');
    }

    public function test_it_accepts_a_synthetic_eleven_digit_bvn_in_test_mode(): void
    {
        Http::fake([
            'api.paystack.co/customer/CUS_test123/identification' => Http::response([
                'status' => true,
                'message' => 'Customer Identification in progress',
            ]),
        ]);

        $result = app(PaystackCollectionAccountProvider::class)->validateCustomerIdentification('CUS_test123', [
            'country' => 'NG',
            'type' => 'bank_account',
            'account_number' => '0111111111',
            'bvn' => '22222222222',
            'bank_code' => '007',
            'first_name' => 'Uchenna',
            'last_name' => 'Okoro',
        ]);

        $this->assertTrue($result['status']);
        Http::assertSent(fn ($request): bool => $request['bvn'] === '22222222222');
    }

    public function test_it_rejects_a_twelve_digit_bvn_before_calling_paystack(): void
    {
        Http::fake();

        try {
            app(PaystackCollectionAccountProvider::class)->validateCustomerIdentification('CUS_test123', [
                'country' => 'NG',
                'type' => 'bank_account',
                'account_number' => '0111111111',
                'bvn' => '222222222222',
                'bank_code' => '007',
                'first_name' => 'Uchenna',
                'last_name' => 'Okoro',
            ]);

            $this->fail('A twelve-digit BVN must be rejected.');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    public function test_it_assigns_only_test_bank_for_an_existing_customer(): void
    {
        Http::fake([
            'api.paystack.co/dedicated_account' => Http::response([
                'status' => true,
                'data' => ['id' => 97, 'account_number' => '6731105168', 'assigned' => true],
            ]),
        ]);

        $result = app(PaystackCollectionAccountProvider::class)->assignDedicatedAccount('CUS_test123');

        $this->assertSame('6731105168', $result['data']['account_number']);
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/dedicated_account')
            && $request['customer'] === 'CUS_test123'
            && $request['preferred_bank'] === 'test-bank');
    }

    public function test_it_rejects_invalid_customer_codes_before_any_provider_request(): void
    {
        Http::fake();

        $this->expectException(InvalidArgumentException::class);
        app(PaystackCollectionAccountProvider::class)->assignDedicatedAccount('not-a-customer');
    }

    public function test_it_rejects_non_test_bank_assignment(): void
    {
        Http::fake();

        $this->expectException(InvalidArgumentException::class);
        app(PaystackCollectionAccountProvider::class)->assignDedicatedAccount('CUS_test123', 'titan-paystack');
    }

    public function test_it_fetches_customer_and_requeries_a_dedicated_account(): void
    {
        Http::fake([
            'api.paystack.co/customer/CUS_test123' => Http::response(['status' => true, 'data' => ['customer_code' => 'CUS_test123']]),
            'api.paystack.co/dedicated_account/requery*' => Http::response(['status' => true, 'message' => 'Requery started']),
        ]);

        $provider = app(PaystackCollectionAccountProvider::class);
        $customer = $provider->fetchCustomer('CUS_test123');
        $requery = $provider->requeryDedicatedAccount('0123456789', 'test-bank', '2026-12-12');

        $this->assertSame('CUS_test123', $customer['data']['customer_code']);
        $this->assertTrue($requery['status']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'account_number=0123456789')
            && str_contains($request->url(), 'provider_slug=test-bank')
            && str_contains($request->url(), 'date=2026-12-12'));
    }

    public function test_it_rejects_invalid_customer_phone_numbers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(PaystackCollectionAccountProvider::class)->createCustomer([
            'email' => 'customer@example.test',
            'first_name' => 'Ada',
            'last_name' => 'Okafor',
            'phone' => '08012345678',
        ]);
    }
}
