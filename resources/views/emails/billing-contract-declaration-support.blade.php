A customer sent a {{ $declaration->type->value }} through the public form. Nothing has changed at Stripe yet: {{ $reason }}.

@unless ($refused)
It may already be legally valid from the time we received it, so please settle it soon.
@endunless
Replying to this email writes to the customer.

Declaration: {{ $declaration->id }}
Received: {{ $declaration->created_at->toDateTimeString() }} UTC
Name: {!! $declaration->name !!}
Email: {!! $declaration->email !!}
Contract number given: {!! $declaration->contract_number ?? 'none' !!}
Contract found: {{ $declaration->contract?->number ?? 'none' }}
@if ($declaration->cancellation_kind)
Type: {{ $declaration->cancellation_kind->value }}
Requested end: {{ $declaration->requested_effective_date?->toDateString() ?? 'earliest possible date' }}
@endif
@if ($declaration->reason)
Reason: {!! $declaration->reason !!}
@endif

@if ($refused)
The customer was told that we could not carry it out and that you will reply. They can still cancel.
@elseif ($byHand)
Decide when the contract ends, end it at Stripe and tell the customer.
@else
Check that the customer really sent it, then carry it out with:
php artisan billing:approve-declaration {{ $declaration->id }} --by=YOUR_NAME{{ $declaration->contract ? '' : ' --contract=CONTRACT_NUMBER' }}
@endif
