@php
    /** @var string $headline */
    /** @var bool $isUsedUp */
    /** @var string $billingUrl */
@endphp

<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>{{ $headline }}</title>
    </head>
    <body style="font-family: Arial, sans-serif; line-height: 1.5; color: #111;">
        <h1 style="margin: 0 0 16px 0;">{{ $headline }}</h1>
        <p style="margin: 0 0 16px 0;">
            @if ($isUsedUp)
                New AI translations are paused until you add credit.
            @else
                New AI translations pause when it is used up. Add credit now to keep them running.
            @endif
            Your published translations keep being served either way.
        </p>
        <p style="margin: 0 0 24px 0;">
            <a
                href="{{ $billingUrl }}"
                style="background: #111; color: #fff; text-decoration: none; padding: 10px 18px; border-radius: 6px; display: inline-block;"
            >
                Add AI credit
            </a>
        </p>
        <p style="margin: 0; color: #666;">We send this once each time the credit runs low.</p>
    </body>
</html>
