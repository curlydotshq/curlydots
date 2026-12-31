<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>{{ $title }}</title>
    </head>
    <body style="font-family: Arial, sans-serif; line-height: 1.5; color: #111;">
        <h1 style="margin: 0 0 16px 0;">{{ $title }}</h1>
        @if ($suggested)
            <p style="margin: 0 0 16px 0;">{{ __('billing.receipt.unmatched_number', ['number' => $declaration->contract_number]) }}</p>
            <p style="margin: 0 0 16px 0;">{{ __($isPlan ? 'billing.verification.suggest_plan' : 'billing.verification.suggest_credit', ['number' => $contractNumber]) }}</p>
        @else
            <p style="margin: 0 0 16px 0;">{{ __($isWithdrawal ? 'billing.verification.intro_withdrawal' : 'billing.verification.intro_cancellation', ['number' => $contractNumber]) }}</p>
        @endif
        @if ($endDate)
            <p style="margin: 0 0 16px 0;">{{ __('billing.verification.ends_on', ['date' => $endDate]) }}</p>
        @endif
        <p style="margin: 0 0 16px 0;"><a href="{{ $confirmUrl }}" style="display: inline-block; padding: 10px 18px; background: #111; color: #fff; text-decoration: none; border-radius: 6px;">{{ $button }}</a></p>
        <p style="margin: 0 0 16px 0;">{{ __('billing.verification.effect', ['date' => $validUntil]) }}</p>
        @if ($suggested)
            <p style="margin: 0 0 16px 0;">{{ __('billing.verification.other_contract') }}</p>
        @endif
        <p style="margin: 0 0 16px 0;">{{ __('billing.verification.not_you') }}</p>
        <h2 style="margin: 24px 0 8px 0; font-size: 16px;">{{ __('billing.verification.receipt') }}</h2>

        @include('emails.billing-contract-declaration-details')

        <p style="margin: 0; color: #555;">{{ __('billing.questions', ['email' => $supportEmail, 'phone' => $supportPhone]) }}</p>
    </body>
</html>
