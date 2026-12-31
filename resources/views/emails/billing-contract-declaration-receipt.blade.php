@php
    use App\Modules\Billing\Enums\CancellationKind;
    use App\Modules\Billing\Enums\ContractDeclarationOutcome as Outcome;

    /** @var \App\Modules\Billing\Models\BillingContractDeclaration $declaration */
    $outcome = $declaration->outcome;
    $end = $effectiveAt ? __($isWithdrawal ? 'billing.receipt.ended_on' : 'billing.receipt.ends_on', ['date' => $effectiveAt]) : null;
@endphp

<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>{{ $title }}</title>
    </head>
    <body style="font-family: Arial, sans-serif; line-height: 1.5; color: #111;">
        <h1 style="margin: 0 0 16px 0;">{{ $title }}</h1>

        @include('emails.billing-contract-declaration-details')

        <p style="margin: 0 0 16px 0;">
            @switch($outcome)
                @case(Outcome::Processed)
                    {{ $end }}
                    @if ($refund)
                        {{ __('billing.receipt.refunding', ['amount' => $refund]) }}
                    @endif
                    @break
                @case(Outcome::RefundPending)
                    {{ $end }} {{ __('billing.receipt.refund_pending', ['amount' => $refundOwed]) }}
                    @break
                @case(Outcome::RefundOwed)
                    {{ $end }} {{ __('billing.receipt.refund_owed', ['amount' => $refundOwed]) }}
                    @break
                @case(Outcome::AlreadyReceived)
                    {{ __('billing.receipt.already_received') }}
                    @break
                @case(Outcome::ProcessingFailed)
                @case(Outcome::Pending)
                    {{ __('billing.receipt.pending') }}
                    @if ($refundOwed)
                        {{ __('billing.receipt.pending_refund', ['amount' => $refundOwed]) }}
                    @endif
                    @break
                @case(Outcome::AlreadyEnded)
                    {{ $effectiveAt ? __('billing.receipt.already_ended_on', ['date' => $effectiveAt]) : __('billing.receipt.already_ended') }}
                    @break
                @case(Outcome::NeedsReview)
                    @if ($declaration->cancellation_kind === CancellationKind::Extraordinary)
                        {{ __('billing.receipt.review_extraordinary') }}
                    @elseif ($declaration->requested_effective_date)
                        {{ __('billing.receipt.review_requested_date') }}
                    @elseif ($declaration->authorized_at)
                        {{ __('billing.receipt.review_support') }}
                    @else
                        {{ __('billing.receipt.review_ambiguous') }}
                    @endif
                    @break
                @case(Outcome::Unmatched)
                    {{ $declaration->contract_number ? __('billing.receipt.unmatched_number', ['number' => $declaration->contract_number]) : __('billing.receipt.unmatched') }}
                    {{ __('billing.receipt.unmatched_next') }}
                    @break
                @default
                    {{ __('billing.receipt.not_carried_out') }}
                    @if ($outcome === Outcome::WithdrawalPeriodOver)
                        {{ __('billing.receipt.withdrawal_period_over', ['date' => $withdrawalEndsAt]) }}
                    @elseif ($outcome === Outcome::NotConsumer)
                        {{ __('billing.receipt.not_consumer') }}
                    @endif
                    {{ __('billing.receipt.support_follows') }}
            @endswitch
        </p>

        <p style="margin: 0; color: #555;">{{ __('billing.questions', ['email' => $supportEmail, 'phone' => $supportPhone]) }}</p>
    </body>
</html>
