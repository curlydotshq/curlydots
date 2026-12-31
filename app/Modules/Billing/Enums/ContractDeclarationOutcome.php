<?php

namespace App\Modules\Billing\Enums;

/**
 * What we did with a withdrawal or cancellation. AwaitingVerification waits for
 * the confirmation link sent to the contract's email address and changes nothing.
 * Pending, ProcessingFailed and RefundPending belong to an authorized declaration
 * that holds its contract and are resumed by billing:retry-declarations.
 * RefundOwed, NeedsReview and the rejections are left to support, who get an
 * email. NeedsReview changes no contract on its own: the declaration could mean
 * several contracts, was never confirmed, names a reason or a date a person must
 * judge, its name does not match, or Stripe's state needs a person (a missing
 * subscription, a disputed payment).
 */
enum ContractDeclarationOutcome: string
{
    case AwaitingVerification = 'awaiting_verification';
    case Pending = 'pending';
    case RefundPending = 'refund_pending';
    case Processed = 'processed';
    case RefundOwed = 'refund_owed';
    case AlreadyReceived = 'already_received';
    case Unmatched = 'unmatched';
    case NeedsReview = 'needs_review';
    case AlreadyEnded = 'already_ended';
    case WithdrawalPeriodOver = 'withdrawal_period_over';
    case NotConsumer = 'not_consumer';
    case ProcessingFailed = 'processing_failed';

    /**
     * Outcomes of a public declaration that support is emailed about.
     */
    public const LEFT_TO_SUPPORT = [self::Unmatched, self::NeedsReview, self::WithdrawalPeriodOver, self::NotConsumer];
}
