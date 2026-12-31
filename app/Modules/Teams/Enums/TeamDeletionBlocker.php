<?php

namespace App\Modules\Teams\Enums;

/**
 * Why a team cannot be deleted yet. Each one names something that deleting the team
 * would leave behind, or make impossible to settle, outside our database.
 */
enum TeamDeletionBlocker: string
{
    case VaultKey = 'vault_key';
    case AiWorkRunning = 'ai_work_running';
    case Subscription = 'subscription';
    case PendingCheckout = 'pending_checkout';
    case PendingDeclaration = 'pending_declaration';
    case OpenDispute = 'open_dispute';
    case UnusedCredit = 'unused_credit';
    case BillingUnavailable = 'billing_unavailable';

    public function message(): string
    {
        return match ($this) {
            self::VaultKey => "Remove the team's AI provider key first and wait until its removal is confirmed.",
            self::AiWorkRunning => 'AI translations are still running. Wait until they finish.',
            self::Subscription => 'The team has a Cloud plan that has not ended. Cancel it and wait until the paid period is over.',
            self::PendingCheckout => 'A payment is still open or being processed. Complete it, or wait up to 24 hours for an unpaid checkout to expire.',
            self::PendingDeclaration => 'A withdrawal or cancellation is still being processed. Wait until it is settled.',
            self::OpenDispute => 'A payment of this team is disputed. Wait until the dispute is closed.',
            self::UnusedCredit => 'The team has unused purchased AI credit. Use it up, or cancel the top-up to get the unused part refunded.',
            self::BillingUnavailable => 'We could not check open payments with our payment provider. Try again in a moment.',
        };
    }

    /**
     * The team page where the owner can resolve it, if there is one.
     */
    public function page(): ?string
    {
        return match ($this) {
            self::VaultKey => 'ai-key',
            self::AiWorkRunning, self::BillingUnavailable => null,
            default => 'billing',
        };
    }
}
