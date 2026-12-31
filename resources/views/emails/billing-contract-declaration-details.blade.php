@php
    /** @var \App\Modules\Billing\Models\BillingContractDeclaration $declaration */
    $label = 'padding: 2px 16px 2px 0; color: #555; vertical-align: top;';
@endphp

<table style="border-collapse: collapse; margin: 0 0 16px 0;">
    <tr><td style="{{ $label }}">{{ __('billing.receipt.received') }}</td><td>{{ $receivedAt }}</td></tr>
    <tr><td style="{{ $label }}">{{ __('billing.receipt.contract') }}</td><td>{{ $declaration->contract_number ?? __('billing.receipt.no_contract_number') }}</td></tr>
    <tr><td style="{{ $label }}">{{ __('billing.receipt.name') }}</td><td>{{ $declaration->name }}</td></tr>
    <tr><td style="{{ $label }}">{{ __('billing.receipt.email') }}</td><td>{{ $declaration->email }}</td></tr>
    <tr><td style="{{ $label }}">{{ __('billing.receipt.declaration') }}</td><td>{{ __($isWithdrawal ? 'billing.receipt.withdrawal_statement' : 'billing.receipt.cancellation_statement') }}</td></tr>
    @if ($declaration->cancellation_kind)
        <tr><td style="{{ $label }}">{{ __('billing.receipt.kind') }}</td><td>{{ __('billing.receipt.kind_'.$declaration->cancellation_kind->value) }}</td></tr>
        <tr><td style="{{ $label }}">{{ __('billing.receipt.requested_end') }}</td><td>{{ $requestedEnd ?? __('billing.receipt.earliest_possible') }}</td></tr>
    @endif
    @if ($declaration->reason)
        <tr><td style="{{ $label }}">{{ __('billing.receipt.reason') }}</td><td style="white-space: pre-line;">{{ $declaration->reason }}</td></tr>
    @endif
</table>
