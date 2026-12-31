<!DOCTYPE html>
<html lang="{{ $locale }}">
    <head>
        <meta charset="utf-8">
        <title>{{ $terms['title'] }} ({{ $version }})</title>
    </head>
    <body style="font-family: Arial, sans-serif; color: #111; line-height: 1.5; max-width: 760px; margin: 0 auto; padding: 24px;">
        <h1 style="font-size: 22px; margin: 0 0 4px 0;">{{ $terms['title'] }}</h1>
        <p style="margin: 0 0 4px 0; color: #555;">{{ $terms['updatedAt'] }} · {{ $terms['version'] ?? __('billing.terms_document.version', ['version' => $version], $locale) }}</p>
        <p style="margin: 0 0 20px 0; color: #555;">{{ __('billing.terms_document.contract', ['number' => $contractNumber, 'date' => $acceptedAt], $locale) }}</p>
        @foreach ($terms['intro'] as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
        @foreach ($terms['sections'] as $section)
            <h2 @if (isset($section['id'])) id="{{ $section['id'] }}" @endif style="font-size: 17px; margin: 24px 0 8px 0;">{{ $section['heading'] }}</h2>
            @foreach ($section['paragraphs'] ?? [] as $paragraph)
                <p>{{ $paragraph }}</p>
            @endforeach
            @if (! empty($section['items']))
                <ul>
                    @foreach ($section['items'] as $item)
                        <li>{{ $item }}</li>
                    @endforeach
                </ul>
            @endif
        @endforeach
    </body>
</html>
