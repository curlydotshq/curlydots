<?php

namespace App\Modules\Translations\Mail;

use App\Models\Project;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Translations\Enums\TranslationQaSeverity;
use App\Modules\Translations\Models\TranslationQaFinding;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;

/**
 * New unresolved findings in all projects of one person.
 */
class TranslationQaDigestMail extends Mailable
{
    /**
     * @param  list<array{project: Project, errors: int, warnings: int, examples: list<TranslationQaFinding>}>  $projects
     */
    public function __construct(public array $projects) {}

    public function envelope(): Envelope
    {
        $counts = $this->countsLabel(array_sum(array_column($this->projects, 'errors')), array_sum(array_column($this->projects, 'warnings')));

        return new Envelope(subject: sprintf('Translation check: %s', $counts));
    }

    public function content(): Content
    {
        $frontendUrl = rtrim((string) config('app.frontend_url'), '/');

        return new Content(
            view: 'emails.translation-qa-digest',
            with: [
                'projectSections' => array_map(fn (array $entry): array => [
                    'name' => $entry['project']->name,
                    'team' => $entry['project']->team->name,
                    'counts' => $this->countsLabel($entry['errors'], $entry['warnings']),
                    'url' => "{$frontendUrl}/t/{$entry['project']->team->slug}/p/{$entry['project']->slug}/translations?qa="
                        .($entry['errors'] > 0 ? TranslationQaSeverity::Error->value : TranslationQaSeverity::Warning->value),
                    'examples' => array_map(static fn (TranslationQaFinding $finding): array => [
                        'key' => $finding->translationKey->key,
                        'language' => app(LanguageTokenService::class)->humanReadableLabel($finding->language_code),
                        'message' => Str::limit($finding->check_type->message($finding->expected, $finding->actual), 200),
                    ], $entry['examples']),
                    'more' => $entry['errors'] + $entry['warnings'] - count($entry['examples']),
                ], $this->projects),
                'settingsUrl' => $frontendUrl.'/settings/profile',
            ],
        );
    }

    private function countsLabel(int $errors, int $warnings): string
    {
        return implode(' and ', array_filter([
            $errors > 0 ? $errors.' new '.Str::plural('error', $errors) : null,
            $warnings > 0 ? $warnings.' new '.Str::plural('warning', $warnings) : null,
        ]));
    }
}
