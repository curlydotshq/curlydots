@php
    /** @var string $teamName */
    /** @var string $downgradeDate */
    /** @var string $billingUrl */
@endphp

<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Payment failed</title>
    </head>
    <body style="font-family: Arial, sans-serif; line-height: 1.5; color: #111;">
        <h1 style="margin: 0 0 16px 0;">The renewal payment for {{ $teamName }} failed</h1>
        <p style="margin: 0 0 16px 0;">
            AI translation is paused. Your published translations keep being served.
        </p>
        <p style="margin: 0 0 16px 0;">
            Update your payment method or, if your subscription has ended, restart Cloud.
            Without a paid subscription, your team moves to the free plan on {{ $downgradeDate }}.
        </p>
        <p style="margin: 0 0 24px 0;">
            <a
                href="{{ $billingUrl }}"
                style="background: #111; color: #fff; text-decoration: none; padding: 10px 18px; border-radius: 6px; display: inline-block;"
            >
                Manage billing
            </a>
        </p>
    </body>
</html>
