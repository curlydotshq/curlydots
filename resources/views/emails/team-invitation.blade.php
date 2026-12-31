@php
    /** @var string $teamName */
    /** @var string $inviterName */
    /** @var string $invitationUrl */
@endphp

<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Team invitation</title>
    </head>
    <body style="font-family: Arial, sans-serif; line-height: 1.5; color: #111;">
        <h1 style="margin: 0 0 16px 0;">You have been invited to join {{ $teamName }}</h1>
        <p style="margin: 0 0 16px 0;">
            {{ $inviterName }} invited you to join the team on CurlyDots.
        </p>
        <p style="margin: 0 0 24px 0;">
            <a
                href="{{ $invitationUrl }}"
                style="background: #111; color: #fff; text-decoration: none; padding: 10px 18px; border-radius: 6px; display: inline-block;"
            >
                Review invitation
            </a>
        </p>
        <p style="margin: 0; color: #555;">
            If you were not expecting this invitation, you can ignore this email.
        </p>
    </body>
</html>
