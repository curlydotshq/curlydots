<?php

namespace App\Modules\Translations\Services\Qa;

use App\Models\Project;
use App\Models\User;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\TranslationQaSeverity;
use App\Modules\Translations\Mail\TranslationQaDigestMail;
use App\Modules\Translations\Models\TranslationQaFinding;
use App\Modules\Translations\Models\TranslationRepair;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Throwable;

/**
 * Tells people about new unresolved findings in one email for all their projects, at most
 * once in any 24 hours. Every finding is reported to a person once.
 */
class TranslationQaDigest
{
    private const COOLDOWN_HOURS = 24;

    /** Leaves time to correct a text right after saving it. */
    private const SETTLED_AFTER_MINUTES = 15;

    /** A translation of a changed source text is normally renewed within this time. */
    private const OUTDATED_AFTER_HOURS = 6;

    private const EXAMPLES_PER_PROJECT = 3;

    public function __construct(private ProjectSettingsService $settings) {}

    /**
     * People who may be due: members of a project with open findings. send() decides.
     *
     * @return list<int>
     */
    public function recipientIds(): array
    {
        $projectIds = $this->settledFindings()->distinct()->pluck('project_id');

        /** @var list<int> */
        return $this->mayReceive(User::query())
            ->whereHas('teams', static fn (Builder $team) => $team->whereIn('teams.id', Project::query()->whereKey($projectIds)->select('team_id')))
            ->pluck('id')->all();
    }

    /**
     * @return bool whether an email was sent
     */
    public function send(User $user): bool
    {
        $findings = $this->newFindings($user);

        if ($findings->isEmpty()) {
            return false;
        }

        $previous = $user->translation_qa_emailed_at;

        // Recorded before sending: a crash may lose an email but never repeats one.
        $isClaimed = DB::transaction(function () use ($user, $findings): bool {
            if ($this->mayReceive(User::query()->whereKey($user->id))->toBase()->update(['translation_qa_emailed_at' => now()]) !== 1) {
                return false;
            }

            foreach ($findings->modelKeys() as $findingId) {
                $notices[] = ['user_id' => $user->id, 'translation_qa_finding_id' => $findingId];
            }

            foreach (array_chunk($notices ?? [], 500) as $chunk) {
                DB::table('translation_qa_notices')->insertOrIgnore($chunk);
            }

            return true;
        });

        if (! $isClaimed) {
            return false;
        }

        try {
            Mail::to($user->email)->send(new TranslationQaDigestMail($this->projects($findings)));
        } catch (Throwable $exception) {
            DB::transaction(static function () use ($user, $findings, $previous): void {
                User::query()->whereKey($user->id)->toBase()->update(['translation_qa_emailed_at' => $previous]);

                foreach (array_chunk($findings->modelKeys(), 500) as $chunk) {
                    DB::table('translation_qa_notices')->where('user_id', $user->id)->whereIn('translation_qa_finding_id', $chunk)->delete();
                }
            });

            throw $exception;
        }

        return true;
    }

    /**
     * People who want the emails and got none within the last 24 hours. Only the hosted
     * version asks people to verify their address, so only there it has to be verified.
     *
     * @param  Builder<User>  $users
     * @return Builder<User>
     */
    private function mayReceive(Builder $users): Builder
    {
        return $users->where('translation_qa_emails', true)
            ->when(config('billing.enabled'), static fn (Builder $user) => $user->whereNotNull('email_verified_at'))
            ->where(static fn (Builder $user) => $user
                ->whereNull('translation_qa_emailed_at')
                ->orWhere('translation_qa_emailed_at', '<=', now()->subHours(self::COOLDOWN_HOURS)));
    }

    /**
     * Findings that appeared after the person joined the team and switched the emails on,
     * in projects and languages that are still in use.
     *
     * @return Collection<int, TranslationQaFinding>
     */
    private function newFindings(User $user): Collection
    {
        $joinedAt = $user->teams()->pluck('team_user.created_at', 'teams.id');
        $since = $user->translation_qa_emails_enabled_at;
        $findings = new Collection;

        foreach ($user->accessibleProjects()->get() as $project) {
            try {
                $languages = $this->settings->getForProject($project)->translated_languages;
            } catch (UnprocessableEntityHttpException) {
                continue;
            }

            $findings = $findings->concat($this->settledFindings()
                ->where('project_id', $project->id)
                ->whereIn('language_code', $languages)
                ->when($joinedAt->get($project->team_id), static fn (Builder $query, $date) => $query->where('created_at', '>=', $date))
                ->when($since, static fn (Builder $query, $date) => $query->where('created_at', '>=', $date))
                ->whereDoesntHave('notifiedUsers', static fn (Builder $notified) => $notified->whereKey($user->id))
                ->orderBy('id')
                ->get());
        }

        return $findings;
    }

    /**
     * Findings in final texts. A pending correction or a source text that was changed a
     * short while ago will still replace the translation.
     *
     * @return Builder<TranslationQaFinding>
     */
    private function settledFindings(): Builder
    {
        return TranslationQaFinding::query()->unresolved()
            ->where('is_notifiable', true)
            ->where('created_at', '<=', now()->subMinutes(self::SETTLED_AFTER_MINUTES))
            ->where(static fn (Builder $finding) => $finding
                ->where('created_at', '<=', now()->subHours(self::OUTDATED_AFTER_HOURS))
                ->orWhereHas('targetValue', static fn (Builder $target) => $target
                    ->whereNull('translation_values.source_value_id')
                    ->orWhereColumn('translation_values.source_value_id', 'translation_qa_findings.source_value_id')))
            ->whereNotExists(TranslationRepair::query()
                ->whereColumn('translation_repairs.translation_key_id', 'translation_qa_findings.translation_key_id')
                ->whereColumn('translation_repairs.language_code', 'translation_qa_findings.language_code')
                ->toBase());
    }

    /**
     * @param  Collection<int, TranslationQaFinding>  $findings
     * @return list<array{project: Project, errors: int, warnings: int, examples: list<TranslationQaFinding>}>
     */
    private function projects(Collection $findings): array
    {
        $projects = [];

        foreach ($findings->load('project.team')->groupBy('project_id') as $ofProject) {
            $isError = static fn (TranslationQaFinding $finding): bool => $finding->severity === TranslationQaSeverity::Error;
            $errors = $ofProject->filter($isError);
            $projects[] = [
                'project' => $ofProject->firstOrFail()->project,
                'errors' => $errors->count(),
                'warnings' => $ofProject->count() - $errors->count(),
                'examples' => array_values($errors->concat($ofProject->reject($isError))->take(self::EXAMPLES_PER_PROJECT)->all()),
            ];
        }

        usort($projects, static fn (array $a, array $b): int => $b['errors'] <=> $a['errors'] ?: $b['warnings'] <=> $a['warnings']);

        return $projects;
    }
}
