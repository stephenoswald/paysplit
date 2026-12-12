<?php

namespace Tests\Unit;

use App\Services\Payments\PaystackTransferProvider;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class PaystackTransferProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.paystack.secret_key' => 'sk_test_transfers',
            'services.paystack.base_url' => 'https://api.paystack.co',
        ]);
    }

    public function test_it_resolves_bank_account_creates_recipient_and_initiates_transfer(): void
    {
        Http::fake([
            'api.paystack.co/bank/resolve*' => Http::response(['status' => true, 'data' => ['account_number' => '1000000001', 'account_name' => 'Test Recipient']]),
            'api.paystack.co/transferrecipient' => Http::response(['status' => true, 'data' => [
                'recipient_code' => 'RCP_test123',
                'domain' => 'test',
                'details' => ['account_number' => '1000000001', 'bank_code' => '057'],
            ]]),
            'api.paystack.co/transfer' => Http::response(['status' => true, 'data' => ['reference' => 'paysplit-transfer-0001', 'status' => 'success']]),
        ]);

        $provider = app(PaystackTransferProvider::class);
        $resolved = $provider->resolveBankAccount('1000000001', '057');
        $recipient = $provider->createRecipient([
            'name' => 'Test Recipient',
            'account_number' => '1000000001',
            'bank_code' => '057',
        ]);
        $transfer = $provider->initiateTransfer(125000, 'RCP_test123', 'paysplit-transfer-0001', 'PaySplit beneficiary allocation');

        $this->assertSame('Test Recipient', $resolved['data']['account_name']);
        $this->assertSame('RCP_test123', $recipient['data']['recipient_code']);
        $this->assertSame('paysplit-transfer-0001', $transfer['data']['reference']);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.paystack.co/transfer'
            && $request['source'] === 'balance'
            && $request['amount'] === 125000
            && $request['currency'] === 'NGN'
            && $request['recipient'] === 'RCP_test123'
            && $request['reference'] === 'paysplit-transfer-0001'
            && $request->hasHeader('Authorization', 'Bearer sk_test_transfers'));
    }

    public function test_it_verifies_a_transfer_by_reference(): void
    {
        Http::fake([
            'api.paystack.co/transfer/verify/paysplit-transfer-0001' => Http::response([
                'status' => true,
                'data' => ['reference' => 'paysplit-transfer-0001', 'status' => 'success'],
            ]),
        ]);

        $result = app(PaystackTransferProvider::class)->verifyTransfer('paysplit-transfer-0001');

        $this->assertSame('success', $result['data']['status']);
    }

    public function test_it_rejects_invalid_amount_and_reference_before_sending_requests(): void
    {
        $provider = app(PaystackTransferProvider::class);

        try {
            $provider->initiateTransfer(0, 'RCP_test123', 'paysplit-transfer-0001', 'test');
            $this->fail('Zero-value transfer must be rejected.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $provider->initiateTransfer(100, 'RCP_test123', 'bad', 'test');
    }

    public function test_it_blocks_transfer_api_calls_in_production(): void
    {
        app()->detectEnvironment(fn () => 'production');

        $this->expectException(RuntimeException::class);
        app(PaystackTransferProvider::class)->verifyTransfer('paysplit-transfer-0001');
    }

    public function test_it_rejects_a_transfer_verification_response_for_a_different_reference(): void
    {
        Http::fake([
            'api.paystack.co/transfer/verify/paysplit-transfer-0001' => Http::response([
                'status' => true,
                'data' => ['reference' => 'some-other-transfer', 'status' => 'success'],
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        app(PaystackTransferProvider::class)->verifyTransfer('paysplit-transfer-0001');
    }
}
