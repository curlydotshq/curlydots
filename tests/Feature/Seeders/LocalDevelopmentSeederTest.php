<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Teams\Models\TeamInvitation;
use App\Modules\Translations\Models\TranslationValue;
use Database\Seeders\LocalDevelopmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('local development random translation seeding creates 2-3 versions for most values', function () {
    fake()->seed(1234);

    $project = Project::factory()->create();

    $seeder = new class extends LocalDevelopmentSeeder
    {
        public function seedRandomTranslationsForProject(Project $project, int $count): void
        {
            $this->seedRandomTranslations($project, $count);
        }
    };

    $seeder->seedRandomTranslationsForProject($project, 120);

    $versionCounts = TranslationValue::query()
        ->join('translation_keys', 'translation_keys.id', '=', 'translation_values.translation_key_id')
        ->where('translation_keys.project_id', $project->id)
        ->selectRaw('translation_values.translation_key_id, translation_values.language_code, COUNT(*) as version_count')
        ->groupBy('translation_values.translation_key_id', 'translation_values.language_code')
        ->pluck('version_count')
        ->map(static fn ($versionCount): int => (int) $versionCount);

    expect($versionCounts)->not->toBeEmpty();
    expect($versionCounts->min())->toBeGreaterThanOrEqual(1);
    expect($versionCounts->max())->toBeLessThanOrEqual(3);

    $multiVersionCount = $versionCounts->filter(static fn (int $versionCount): bool => $versionCount >= 2 && $versionCount <= 3)->count();
    $singleVersionCount = $versionCounts->filter(static fn (int $versionCount): bool => $versionCount === 1)->count();
    $multiVersionRatio = $multiVersionCount / $versionCounts->count();

    expect($multiVersionRatio)->toBeGreaterThan(0.7);
    expect($singleVersionCount)->toBeGreaterThan(0);
});

test('local development seeder creates members and invitations for each seeded project team', function () {
    $seeder = app(LocalDevelopmentSeeder::class);
    $seeder->run();

    $localUser = User::query()->where('email', 'local@curlydots.com')->first();
    expect($localUser)->not->toBeNull();

    $projects = Project::query()
        ->with(['team.users', 'team.invitations'])
        ->get();

    expect($projects)->not->toBeEmpty();

    $projects->each(function (Project $project): void {
        expect($project->team)->toBeInstanceOf(Team::class);
        expect($project->team->users->count())->toBeGreaterThanOrEqual(3);
        expect($project->team->invitations->count())->toBeGreaterThanOrEqual(3);

        $ownerCount = $project->team->users
            ->filter(static fn (User $member): bool => $member->pivot?->role === 'owner')
            ->count();

        expect($ownerCount)->toBeGreaterThanOrEqual(1);
        expect(
            $project->team->invitations->every(
                static fn (TeamInvitation $invitation): bool => $invitation->expires_at !== null && $invitation->expires_at->isFuture(),
            ),
        )->toBeTrue();
    });
});
