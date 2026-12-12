<?php

namespace Tests\Unit;

use App\Enums\VerificationStatus;
use App\Models\User;
use App\Services\Verification\MockVerificationProvider;
use Tests\TestCase;

class MockVerificationProviderTest extends TestCase
{
    public function test_mock_verification_is_always_marked_as_simulated(): void
    {
        config(['services.kyc.mock_outcome' => 'verified']);

        $provider = new MockVerificationProvider;
        $started = $provider->startVerification(new User);
        $result = $provider->getVerificationStatus($started['reference']);

        $this->assertSame(VerificationStatus::Pending->value, $started['status']);
        $this->assertTrue($started['simulated']);
        $this->assertSame(VerificationStatus::Approved->value, $result['status']);
        $this->assertTrue($result['simulated']);
        $this->assertStringStartsWith('mock_', $result['reference']);
    }

    public function test_mock_provider_does_not_accept_non_mock_references(): void
    {
        $this->expectException(\RuntimeException::class);

        (new MockVerificationProvider)->getVerificationStatus('real-provider-reference');
    }

    public function test_unknown_mock_outcomes_fall_back_to_pending(): void
    {
        config(['services.kyc.mock_outcome' => 'unknown-status']);

        $provider = new MockVerificationProvider;
        $started = $provider->startVerification(new User);
        $result = $provider->getVerificationStatus($started['reference']);

        $this->assertSame(VerificationStatus::Pending->value, $result['status']);
        $this->assertTrue($result['simulated']);
    }

    public function test_legacy_mock_outcomes_are_normalized_to_domain_statuses(): void
    {
        config(['services.kyc.mock_outcome' => 'failed']);

        $provider = new MockVerificationProvider;
        $started = $provider->startVerification(new User);
        $result = $provider->getVerificationStatus($started['reference']);

        $this->assertSame(VerificationStatus::ProviderError->value, $result['status']);
        $this->assertTrue($result['simulated']);
    }

    public function test_normalized_verification_statuses_cover_the_defined_lifecycle(): void
    {
        $this->assertSame('not_started', VerificationStatus::NotStarted->value);
        $this->assertSame('submitted', VerificationStatus::Submitted->value);
        $this->assertSame('pending', VerificationStatus::Pending->value);
        $this->assertSame('in_review', VerificationStatus::InReview->value);
        $this->assertSame('approved', VerificationStatus::Approved->value);
        $this->assertSame('rejected', VerificationStatus::Rejected->value);
        $this->assertSame('expired', VerificationStatus::Expired->value);
        $this->assertSame('requires_action', VerificationStatus::RequiresAction->value);
        $this->assertSame('provider_error', VerificationStatus::ProviderError->value);
    }
}
