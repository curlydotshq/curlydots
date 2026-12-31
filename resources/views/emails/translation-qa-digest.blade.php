@php
    /** @var list<array{name: string, team: string, counts: string, url: string, examples: list<array{key: string, language: string, message: string}>, more: int}> $projectSections */
    /** @var string $settingsUrl */
@endphp

<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Translation check</title>
    </head>
    <body style="font-family: Arial, sans-serif; line-height: 1.5; color: #111;">
        <h1 style="margin: 0 0 16px 0;">New problems in your translations</h1>
        <p style="margin: 0 0 24px 0;">
            The translation check found differences between source texts and their translations.
            The translations stay published. Correct the texts, or dismiss a finding that is fine as it is.
        </p>
        @foreach ($projectSections as $section)
            <h2 style="margin: 0 0 4px 0; font-size: 18px;">{{ $section['name'] }}</h2>
            <p style="margin: 0 0 8px 0; color: #555;">{{ $section['team'] }} · {{ $section['counts'] }}</p>
            <ul style="margin: 0 0 12px 0; padding-left: 20px;">
                @foreach ($section['examples'] as $example)
                    <li style="margin: 0 0 6px 0; overflow-wrap: anywhere;"><strong>{{ $example['key'] }}</strong> ({{ $example['language'] }}): {{ $example['message'] }}</li>
                @endforeach
                @if ($section['more'] > 0)
                    <li>and {{ $section['more'] }} more</li>
                @endif
            </ul>
            <p style="margin: 0 0 28px 0;">
                <a
                    href="{{ $section['url'] }}"
                    style="background: #111; color: #fff; text-decoration: none; padding: 10px 18px; border-radius: 6px; display: inline-block;"
                >
                    Review translations
                </a>
            </p>
        @endforeach
        <p style="margin: 0; color: #555; font-size: 13px;">
            You get this email at most once in 24 hours, and only for new findings.
            <a href="{{ $settingsUrl }}" style="color: #555;">Turn it off in your profile settings</a>.
        </p>
    </body>
</html>
