<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Jobs\CheckProjectTranslationsJob;
use App\Modules\Translations\Jobs\SendTranslationQaDigestJob;
use App\Modules\Translations\Jobs\SendTranslationQaDigestsJob;
use App\Modules\Translations\Mail\TranslationQaDigestMail;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQaFinding;
use App\Modules\Translations\Models\TranslationRepair;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\Qa\TranslationQaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    Mail::fake();
    Carbon::setTestNow('2026-12-21 10:00:00');
    $this->team = Team::factory()->create();
    $this->user = User::factory()->withTeam($this->team)->create();
    $this->project = digestProject($this->team);
});

function digestProject(Team $team): Project
{
    $project = Project::factory()->for($team)->create();
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));

    return $project;
}

/**
 * A translation a person saved without its variable, long enough ago to be reported.
 */
function digestFinding(Project $project): TranslationQaFinding
{
    $key = TranslationKey::factory()->create(['project_id' => $project->id]);
    TranslationValue::factory()->create(['translation_key_id' => $key->id, 'language_code' => language_token('en'), 'translation_value' => 'Hi {name}', 'version' => 0]);
    digestSave($key, 0, 'Hallo');
    Carbon::setTestNow(now()->addMinutes(20));

    return TranslationQaFinding::query()->where('translation_key_id', $key->id)->sole();
}

function digestSave(TranslationKey $key, int $expectedVersion, string $text): void
{
    app(TranslationValueRepository::class)->createNextVersions($key, [['language_code' => language_token('de'), 'expected_version' => $expectedVersion, 'value' => $text]]);
}

/**
 * Runs the scheduled job and the jobs it queues.
 *
 * @return int how many emails were sent
 */
function digestRun(): int
{
    $before = Mail::sent(TranslationQaDigestMail::class)->count();
    Queue::fake();
    app()->call([new SendTranslationQaDigestsJob, 'handle']);
    Queue::pushed(SendTranslationQaDigestJob::class)->each(fn (SendTranslationQaDigestJob $job) => app()->call([$job, 'handle']));

    return Mail::sent(TranslationQaDigestMail::class)->count() - $before;
}

test('new findings in all projects and teams of a person arrive in one email', function (): void {
    $otherTeam = Team::factory()->create();
    $otherTeam->users()->attach($this->user, ['role' => 'member']);
    $otherProject = digestProject($otherTeam);
    digestFinding($this->project);
    digestFinding($this->project);
    digestFinding($otherProject);

    expect(digestRun())->toBe(1);
    Mail::assertSent(TranslationQaDigestMail::class, function (TranslationQaDigestMail $mail) use ($otherProject): bool {
        $mail->assertHasTo($this->user->email);
        $mail->assertHasSubject('Translation check: 3 new errors');
        $mail->assertSeeInHtml($this->project->name);
        $mail->assertSeeInHtml("/t/{$this->team->slug}/p/{$this->project->slug}/translations?qa=error");
        $mail->assertSeeInHtml("/p/{$otherProject->slug}/translations?qa=error");
        $mail->assertSeeInHtml('(German)');
        $mail->assertSeeInHtml('The variable {name} from the source text is missing.');

        return true;
    });
});

test('nobody gets two emails within 24 hours or the same finding twice', function (): void {
    $first = digestFinding($this->project);
    expect(digestRun())->toBe(1);
    $sentAt = now();

    digestFinding($this->project);
    Carbon::setTestNow($sentAt->clone()->addHours(24)->subSecond());
    expect(digestRun())->toBe(0);
    Carbon::setTestNow($sentAt->clone()->addHours(24));
    expect(digestRun())->toBe(1);
    Mail::assertSent(TranslationQaDigestMail::class, fn (TranslationQaDigestMail $mail): bool => $mail->projects[0]['errors'] === 1);

    // The same discrepancy in a new version is not news.
    digestSave($first->translationKey, 1, 'Guten Tag');
    Carbon::setTestNow(now()->addDays(2));
    expect(digestRun())->toBe(0);
});

test('a finding is not reported', function (Closure $change): void {
    $finding = digestFinding($this->project);
    $change->call($this, $finding);

    expect(digestRun())->toBe(0);
})->with([
    'when the person switched the emails off' => function (): void {
        $this->actingAs($this->user, 'sanctum')->patchJson('/api/user/profile/notifications', ['translation_qa_emails' => false])
            ->assertOk()->assertJsonPath('data.translation_qa_emails', false);
    },
    'from the time the emails were off' => function (): void {
        $this->actingAs($this->user, 'sanctum');
        $this->patchJson('/api/user/profile/notifications', ['translation_qa_emails' => false])->assertOk();
        $this->patchJson('/api/user/profile/notifications', ['translation_qa_emails' => true])->assertOk();
    },
    'when the address is not verified on the hosted version' => function (): void {
        config()->set('billing.enabled', true);
        $this->user->forceFill(['email_verified_at' => null])->save();
    },
    'when the person left the team' => function (): void {
        $this->team->users()->detach($this->user);
    },
    'from before the person joined' => function (): void {
        $this->team->users()->detach($this->user);
        $this->team->users()->attach($this->user, ['role' => 'member']);
    },
    'when it was corrected' => function (TranslationQaFinding $finding): void {
        digestSave($finding->translationKey, 1, 'Hallo {name}');
    },
    'when it was dismissed' => function (TranslationQaFinding $finding): void {
        app(TranslationQaService::class)->setDismissed($this->project, $finding->public_id, $this->user, 0, 1, true);
    },
    'in a language that is not translated any more' => function (): void {
        app(ProjectSettingsService::class)->saveForProject($this->project, new ProjectSettingsData(
            default_language: language_token('en'),
            translated_languages: [language_token('fr')],
            target_language_rules: [],
            translation_rules: '',
            translation_context: '',
            cdn_output_format: 'json',
        ));
    },
    'while a correction is under way' => function (TranslationQaFinding $finding): void {
        TranslationRepair::query()->create([
            'project_id' => $this->project->id, 'translation_key_id' => $finding->translation_key_id, 'language_code' => $finding->language_code,
            'source_language' => language_token('en'), 'source_value_id' => $finding->source_value_id, 'target_version' => 1, 'candidate' => 'Hallo {nom}',
            'processing_mode' => 'standard', 'spend_key' => 'repair:1',
        ]);
    },
]);

test('a person can still correct a text right after saving it', function (): void {
    digestFinding($this->project);
    Carbon::setTestNow(now()->subMinutes(10));
    expect(digestRun())->toBe(0);
});

test('the first check of an existing catalog sends no email', function (): void {
    $key = TranslationKey::factory()->create(['project_id' => $this->project->id]);
    foreach (['en' => 'Hi {name}', 'de' => 'Hallo'] as $language => $text) {
        TranslationValue::factory()->create(['translation_key_id' => $key->id, 'language_code' => language_token($language), 'translation_value' => $text, 'version' => 0]);
    }
    app()->call([new CheckProjectTranslationsJob($this->project->id), 'handle']);
    Carbon::setTestNow(now()->addDay());

    expect(TranslationQaFinding::query()->count())->toBe(1)
        ->and(digestRun())->toBe(0);
});

test('an email that could not be sent is tried again by the next run', function (): void {
    digestFinding($this->project);
    $mailer = Mail::getFacadeRoot();
    Mail::swap(Mockery::mock());
    Mail::shouldReceive('to->send')->once()->andThrow(new RuntimeException('Mail server is down'));
    expect(fn () => app()->call([new SendTranslationQaDigestJob($this->user->id), 'handle']))->toThrow(RuntimeException::class);

    Mail::swap($mailer);
    expect(digestRun())->toBe(1);
});
