<?php

namespace Database\Seeders;

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Services\TeamAiKeyVault;
use App\Modules\AiCredentials\Support\SecretString;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Teams\Models\TeamInvitation;
use App\Modules\Translations\Models\TranslationGlossary;
use App\Modules\Translations\Models\TranslationGlossaryEntry;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQaFinding;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\Qa\TranslationQaService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class LocalDevelopmentSeeder extends Seeder
{
    /**
     * Seed curated local development data.
     */
    public function run(): void
    {
        $user = User::updateOrCreate(
            ['email' => 'local@curlydots.com'],
            [
                'name' => 'Local CurlyDots Dev',
                'password' => Hash::make('secret'),
            ],
        );

        $this->grantLocalSuperadmin($user);

        $teams = [
            [
                'name' => 'Async Avengers',
                'slug' => 'async-avengers',
                'role' => 'owner',
                'projects' => [
                    ['name' => 'Edge Functioneers', 'slug' => 'edge-functioneers'],
                    ['name' => 'Cache Cowboys', 'slug' => 'cache-cowboys'],
                ],
            ],
            [
                'name' => 'Pixel Payload',
                'slug' => 'pixel-payload',
                'role' => 'member',
                'projects' => [
                    ['name' => 'Bundle Benders', 'slug' => 'bundle-benders'],
                    ['name' => 'DOM Rockets', 'slug' => 'dom-rockets'],
                ],
            ],
        ];

        foreach ($teams as $teamData) {
            $team = Team::updateOrCreate(
                ['slug' => $teamData['slug']],
                ['name' => $teamData['name']],
            );

            $team->users()->syncWithoutDetaching([
                $user->id => ['role' => $teamData['role']],
            ]);

            $inviter = $this->seedTeamMembers($team, $user, $teamData['role']);

            if ($teamData['role'] === 'member') {
                $this->seedTeamAiProviderKey($team, $inviter);
            }

            $this->seedTeamInvitations($team, $inviter);

            foreach ($teamData['projects'] as $projectData) {
                $project = Project::updateOrCreate(
                    ['slug' => $projectData['slug'], 'team_id' => $team->id],
                    ['name' => $projectData['name']],
                );

                $this->seedProjectSettings($project);
                $this->seedProjectTranslations($project);
                $this->seedTranslationQaFindings($project, $user);
                $this->seedProjectGlossary($project);
            }
        }
    }

    /**
     * Make the synthetic local developer a superadmin so superadmin-only features
     * such as translation benchmarks can be used locally. Outside the local and
     * testing environments the flag is never granted, even if this seeder runs.
     */
    public function grantLocalSuperadmin(User $user): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $user->forceFill(['is_superadmin' => true])->save();
    }

    /**
     * Give a team its own (made-up) AI provider key, so the read-only view of a
     * member can be tried. Skipped where no master key is configured.
     */
    protected function seedTeamAiProviderKey(Team $team, User $owner): void
    {
        $vault = app(TeamAiKeyVault::class);

        if (! $vault->isAvailable() || $team->aiProviderKey()->exists()) {
            return;
        }

        $vault->store($team, $owner, AiKeyProvider::Anthropic, new SecretString('sk-ant-api03-local-development-key-'.Str::random(32)));
    }

    /**
     * Seed additional members for a team and return an inviter account.
     */
    protected function seedTeamMembers(Team $team, User $localUser, string $localUserRole): User
    {
        $owner = $localUserRole === 'owner' ? $localUser : null;

        $memberDefinitions = [
            [
                'name' => sprintf('%s Owner', $team->name),
                'email' => sprintf('owner+%s@curlydots.com', $team->slug),
                'role' => 'owner',
            ],
            [
                'name' => sprintf('%s Admin', $team->name),
                'email' => sprintf('admin+%s@curlydots.com', $team->slug),
                'role' => 'admin',
            ],
            [
                'name' => sprintf('%s Member', $team->name),
                'email' => sprintf('member+%s@curlydots.com', $team->slug),
                'role' => 'member',
            ],
        ];

        foreach ($memberDefinitions as $memberDefinition) {
            $member = User::updateOrCreate(
                ['email' => $memberDefinition['email']],
                [
                    'name' => $memberDefinition['name'],
                    'password' => Hash::make('secret'),
                ],
            );

            $team->users()->syncWithoutDetaching([
                $member->id => ['role' => $memberDefinition['role']],
            ]);

            if ($memberDefinition['role'] === 'owner' && $owner === null) {
                $owner = $member;
            }
        }

        return $owner ?? $localUser;
    }

    /**
     * Seed pending invitations for a team.
     */
    protected function seedTeamInvitations(Team $team, User $inviter): void
    {
        $invitationDefinitions = [
            [
                'email' => sprintf('invite.member+%s@curlydots.com', $team->slug),
                'role' => 'member',
                'expires_at' => now()->addDays(10),
            ],
            [
                'email' => sprintf('invite.admin+%s@curlydots.com', $team->slug),
                'role' => 'admin',
                'expires_at' => now()->addDays(20),
            ],
            [
                'email' => sprintf('invite.extra+%s@curlydots.com', $team->slug),
                'role' => 'member',
                'expires_at' => now()->addDays(30),
            ],
        ];

        foreach ($invitationDefinitions as $invitationDefinition) {
            TeamInvitation::updateOrCreate(
                [
                    'team_id' => $team->id,
                    'email' => $invitationDefinition['email'],
                ],
                [
                    'uuid' => (string) Str::uuid(),
                    'inviter_id' => $inviter->id,
                    'role' => $invitationDefinition['role'],
                    'token_hash' => hash('sha256', Str::random(64)),
                    'expires_at' => $invitationDefinition['expires_at'],
                ],
            );
        }
    }

    /**
     * Seed project settings for a project.
     */
    protected function seedProjectSettings(Project $project): void
    {
        $settingsService = app(ProjectSettingsService::class);

        $settingsService->saveForProject($project, new ProjectSettingsData(
            default_language: 'en',
            translated_languages: ['es', 'fr', 'de'],
            target_language_rules: [
                'es' => 'Prefer neutral Spanish.',
                'fr' => 'Use formal tone.',
                'de' => 'Keep translations concise.',
            ],
            translation_rules: 'Keep translations concise and friendly.',
            translation_context: 'Local development seed data.',
        ));
    }

    /**
     * Seed generated glossary answers and entries of the team, one of which replaces a generated answer.
     */
    protected function seedProjectGlossary(Project $project): void
    {
        $token = app(LanguageTokenService::class)->canonicalToken(...);
        $pair = static fn (string $target): array => ['project_id' => $project->id, 'source_language' => $token('en'), 'target_language' => $token($target)];

        TranslationGlossary::updateOrCreate($pair('de'), ['terms' => [
            'workspace' => ['translation' => 'Arbeitsbereich', 'meaning' => 'shared area of a team'],
            'charge' => ['translation' => 'Abbuchung', 'meaning' => 'a payment', 'alternatives' => [['translation' => 'Ladung', 'meaning' => 'battery level']]],
            'deployment' => ['translation' => 'Bereitstellung', 'meaning' => 'release of a new version'],
        ]]);
        TranslationGlossary::updateOrCreate($pair('fr'), ['terms' => ['workspace' => ['translation' => 'espace de travail', 'meaning' => 'shared area of a team']]]);

        TranslationGlossaryEntry::updateOrCreate([...$pair('de'), 'term' => 'Workspace'], ['senses' => [['translation' => 'Teambereich', 'meaning' => null]]]);
        TranslationGlossaryEntry::updateOrCreate([...$pair('es'), 'term' => 'Board'], ['senses' => [
            ['translation' => 'tablero', 'meaning' => 'planning view with cards'],
            ['translation' => 'junta directiva', 'meaning' => 'people who lead a company'],
        ]]);
    }

    /**
     * Seed translation keys and values for a project.
     */
    protected function seedProjectTranslations(Project $project): void
    {
        $this->seedCuratedTranslations($project);
        $this->seedRandomTranslations($project, 1000);
    }

    /**
     * Seed random translation keys and values for a project.
     */
    protected function seedRandomTranslations(Project $project, int $count): void
    {
        $languageCodes = ['en', 'es', 'fr', 'de', 'it', 'pt', 'nl', 'ja', 'zh', 'ko'];

        TranslationKey::query()
            ->where('project_id', $project->id)
            ->where('key', 'like', 'seed.random.%')
            ->delete();

        for ($index = 1; $index <= $count; $index++) {
            $translationKey = TranslationKey::create([
                'project_id' => $project->id,
                'key' => sprintf('seed.random.%04d.%s', $index, fake()->slug(3, '.')),
                'context' => fake()->optional(0.7)->sentence(),
            ]);

            $valueCount = fake()->numberBetween(1, count($languageCodes));
            $selectedLanguages = fake()->randomElements($languageCodes, $valueCount);

            if (! in_array('en', $selectedLanguages, true)) {
                $selectedLanguages[] = 'en';
            }

            foreach ($selectedLanguages as $languageCode) {
                $this->seedVersionedTranslationValues(
                    translationKey: $translationKey,
                    languageCode: $languageCode,
                    latestValue: fake()->sentence(),
                );
            }
        }
    }

    /**
     * Seed curated translation keys and values for a project.
     */
    protected function seedCuratedTranslations(Project $project): void
    {
        $translationSets = [
            [
                'key' => 'test.no-translations',
                'context' => 'Used to validate empty translation values handling.',
                'values' => [],
            ],
            [
                'key' => 'test.many-translations',
                'context' => null,
                'values' => [
                    'en' => 'Deploying now',
                    'es' => 'Desplegando ahora',
                    'fr' => 'Déploiement en cours',
                    'de' => 'Wird bereitgestellt',
                    'it' => 'Distribuzione in corso',
                    'pt' => 'Implantando agora',
                    'nl' => 'Bezig met deployen',
                    'ja' => 'デプロイ中',
                ],
            ],
            [
                'key' => 'test.with-context',
                'context' => 'Context-aware tooltip copy for modals.',
                'values' => [
                    'en' => 'Context-aware tooltip',
                    'fr' => 'Info-bulle sensible au contexte',
                    'es' => 'Tooltip consciente del contexto',
                ],
            ],
            [
                'key' => 'test.no-context',
                'context' => null,
                'values' => [
                    'en' => 'No context provided',
                    'de' => 'Kein Kontext vorhanden',
                ],
            ],
            [
                'key' => 'test.single-value-with-context',
                'context' => 'Short label with a single locale translation.',
                'values' => [
                    'en' => 'Single locale label',
                ],
            ],
        ];

        foreach ($translationSets as $set) {
            $translationKey = TranslationKey::updateOrCreate(
                [
                    'project_id' => $project->id,
                    'key' => $set['key'],
                ],
                [
                    'context' => $set['context'],
                ],
            );

            $values = $set['values'];

            if (! array_key_exists('en', $values)) {
                $values['en'] = $set['key'];
            }

            foreach ($values as $languageCode => $translationValue) {
                $this->seedVersionedTranslationValues(
                    translationKey: $translationKey,
                    languageCode: (string) $languageCode,
                    latestValue: (string) $translationValue,
                );
            }
        }
    }

    /**
     * Seed translations the technical checks report as errors and warnings, one of them dismissed.
     */
    protected function seedTranslationQaFindings(Project $project, User $user): void
    {
        $texts = [
            'qa.greeting' => ['en' => 'Hello {name}, welcome back', 'de' => 'Hallo {nombre}, willkommen zurück', 'fr' => 'Bonjour, bon retour'],
            'qa.files' => ['en' => '%s uploaded %d files', 'de' => '%s hat %s Dateien hochgeladen', 'fr' => '%s a importé %d fichiers'],
            'qa.terms' => ['en' => 'Read our <a href="https://curlydots.com/terms">terms</a>', 'de' => 'Lies unsere <a href="https://curlydots.com/agb">AGB</a>', 'fr' => 'Lisez nos <a href="https://curlydots.com/terms">conditions'],
            'qa.address' => ['en' => "CurlyDots\nBerlin", 'de' => 'CurlyDots Berlin', 'fr' => "CurlyDots\nBerlin"],
            'qa.trial' => ['en' => 'Try it free for 14 days', 'de' => '30 Tage kostenlos testen', 'fr' => 'Essai gratuit pendant 14 jours'],
            'qa.brackets' => ['en' => 'Type {name} to insert a name', 'de' => 'Gib {Name} ein, um einen Namen einzufügen', 'fr' => 'Tapez {name} pour insérer un nom'],
        ];
        $values = app(TranslationValueRepository::class);

        foreach ($texts as $key => $byLanguage) {
            $translationKey = TranslationKey::updateOrCreate(['project_id' => $project->id, 'key' => $key]);
            $translationKey->translationValues()->delete();
            $values->createNextVersions($translationKey, array_map(
                static fn (string $language, string $text): array => ['language_code' => $language, 'expected_version' => null, 'value' => $text],
                array_keys($byLanguage),
                $byLanguage,
            ));
        }

        $finding = TranslationQaFinding::query()->where('project_id', $project->id)
            ->whereRelation('translationKey', 'key', 'qa.brackets')->with(['sourceValue', 'targetValue'])->first();

        if ($finding !== null) {
            app(TranslationQaService::class)->setDismissed($project, $finding->public_id, $user, $finding->sourceValue->version, $finding->targetValue->version, true);
        }
    }

    protected function seedVersionedTranslationValues(
        TranslationKey $translationKey,
        string $languageCode,
        string $latestValue,
    ): void {
        TranslationValue::query()
            ->where('translation_key_id', $translationKey->id)
            ->where('language_code', $languageCode)
            ->delete();

        $versionCount = $this->versionCountForKeyLanguage($translationKey->key, $languageCode);

        for ($version = 0; $version < $versionCount; $version++) {
            $isLatestVersion = $version === $versionCount - 1;
            $isAiTranslation = $this->shouldMarkVersionAsAi($translationKey->key, $languageCode, $version, $versionCount);

            $translationValue = new TranslationValue;
            $translationValue->translation_key_id = $translationKey->id;
            $translationValue->language_code = $languageCode;
            $translationValue->translation_value = $isLatestVersion
                ? $latestValue
                : sprintf('%s [rev %d]', $latestValue, $version + 1);
            $translationValue->is_ai_translation = $isAiTranslation;
            $translationValue->version = $version;
            $translationValue->reasoning = $isAiTranslation ? 'Auto-generated local development seed translation.' : null;
            $translationValue->save();
        }
    }

    protected function versionCountForKeyLanguage(string $translationKey, string $languageCode): int
    {
        $bucket = crc32(sprintf('%s|%s', $translationKey, $languageCode)) % 10;

        if ($bucket < 2) {
            return 1;
        }

        return $bucket % 2 === 0 ? 2 : 3;
    }

    protected function shouldMarkVersionAsAi(
        string $translationKey,
        string $languageCode,
        int $version,
        int $versionCount,
    ): bool {
        if ($version === $versionCount - 1) {
            return false;
        }

        $aiBucket = crc32(sprintf('%s|%s|ai', $translationKey, $languageCode));

        return ($aiBucket + $version) % 2 === 0;
    }
}
