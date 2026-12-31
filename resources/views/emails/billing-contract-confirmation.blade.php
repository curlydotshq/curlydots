@php
    /** @var \App\Modules\Billing\Models\BillingContract $contract */
    $label = 'padding: 2px 16px 2px 0; color: #555;';
    $priceKey = $isPlan ? ($isYearly ? 'plan_price_yearly' : 'plan_price_monthly') : 'credit_price';
@endphp

<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>{{ __('billing.confirmation.subject', ['number' => $contract->number]) }}</title>
    </head>
    <body style="font-family: Arial, sans-serif; line-height: 1.5; color: #111;">
        <h1 style="margin: 0 0 16px 0;">{{ __('billing.confirmation.title') }}</h1>
        <p style="margin: 0 0 16px 0;">{{ __('billing.confirmation.intro') }}</p>

        <table style="border-collapse: collapse; margin: 0 0 16px 0;">
            <tr><td style="{{ $label }}">{{ __('billing.confirmation.contract_number') }}</td><td>{{ $contract->number }}</td></tr>
            <tr><td style="{{ $label }}">{{ __('billing.confirmation.team') }}</td><td>{{ $teamName }}</td></tr>
            <tr><td style="{{ $label }}">{{ __('billing.confirmation.concluded') }}</td><td>{{ $concludedAt }}</td></tr>
            @if ($isPlan)
                <tr><td style="{{ $label }}">{{ __('billing.confirmation.product') }}</td><td>{{ __('billing.confirmation.plan_product') }}</td></tr>
            @else
                <tr><td style="{{ $label }}">{{ __('billing.confirmation.product') }}</td><td>{{ $credit ? __('billing.confirmation.credit_product_amount', ['amount' => $credit]) : __('billing.confirmation.credit_product') }}</td></tr>
            @endif
            <tr><td style="{{ $label }}">{{ __('billing.confirmation.price') }}</td><td>{{ __('billing.confirmation.'.$priceKey, ['price' => $price]) }}@if ($chargedTotal) {{ __('billing.confirmation.charged', ['total' => $chargedTotal, 'vat' => $chargedVat]) }} {{ $paidLocally ? __('billing.confirmation.paid_locally', ['amount' => $paidLocally]) : '' }}@endif</td></tr>
            @if ($isPlan)
                <tr><td style="{{ $label }}">{{ __('billing.confirmation.term') }}</td><td>{{ __($isYearly ? 'billing.confirmation.plan_term_yearly' : 'billing.confirmation.plan_term_monthly') }}</td></tr>
            @else
                <tr><td style="{{ $label }}">{{ __('billing.confirmation.how_credit_is_used') }}</td><td>{{ __('billing.confirmation.credit_usage') }}</td></tr>
            @endif
            @if ($contract->company_name || $contract->vat_id)
                <tr><td style="{{ $label }}">{{ __('billing.confirmation.business') }}</td><td>{{ trim(($contract->company_name ?? '').' '.($contract->vat_id ?? '')) }}</td></tr>
            @endif
        </table>

        @if ($contract->isConsumer() && $contract->early_start_consented_at)
            <h2 style="font-size: 16px; margin: 24px 0 8px 0;">{{ __('billing.confirmation.early_start_heading') }}</h2>
            <p style="margin: 0 0 8px 0;">{{ __('billing.confirmation.early_start_intro', ['date' => $consentedAt]) }}</p>
            <blockquote style="margin: 0 0 16px 0; padding-left: 12px; border-left: 3px solid #ccc;">{{ $consent }}</blockquote>
            <p style="margin: 0 0 16px 0;">
                {{ __('billing.confirmation.withdraw_until', ['date' => $withdrawalEndsAt]) }}
                <a href="{{ $withdrawUrl }}">{{ __('billing.withdraw_link') }}</a>.
                {{ __('billing.confirmation.withdrawal_notice') }}
            </p>
        @endif

        <h2 style="font-size: 16px; margin: 24px 0 8px 0;">{{ __('billing.confirmation.cancelling_heading') }}</h2>
        <p style="margin: 0 0 16px 0;">
            {{ __($isPlan ? 'billing.confirmation.cancel_plan' : 'billing.confirmation.cancel_credit') }}
            <a href="{{ $cancelUrl }}">{{ __('billing.cancel_link') }}</a>.
        </p>

        <p style="margin: 0 0 16px 0;">{{ __('billing.confirmation.terms_attached', ['version' => $termsVersion]) }}</p>

        <p style="margin: 0; color: #555;">
            <a href="{{ $termsUrl }}">{{ __('billing.confirmation.terms') }}</a> ·
            <a href="{{ $privacyUrl }}">{{ __('billing.confirmation.privacy') }}</a><br>
            {{ __('billing.confirmation.stripe_receipt') }}
            {{ __('billing.questions', ['email' => $supportEmail, 'phone' => $supportPhone]) }}
        </p>
    </body>
</html>
