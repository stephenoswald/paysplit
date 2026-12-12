<?php

namespace App\Enums;

enum VerificationStatus: string
{
    case NotStarted = 'not_started';
    case Submitted = 'submitted';
    case Pending = 'pending';
    case InReview = 'in_review';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case RequiresAction = 'requires_action';
    case ProviderError = 'provider_error';

    public static function fromMockOutcome(string $outcome): self
    {
        return match ($outcome) {
            'pending' => self::Pending,
            'submitted' => self::Submitted,
            'in_review' => self::InReview,
            'approved', 'verified' => self::Approved,
            'rejected' => self::Rejected,
            'expired' => self::Expired,
            'requires_action' => self::RequiresAction,
            'provider_error', 'failed' => self::ProviderError,
            default => self::Pending,
        };
    }
}
