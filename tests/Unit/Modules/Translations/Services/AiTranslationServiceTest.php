<?php

use App\Models\Project;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\LanguageCatalogService;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\Translations\Services\AiTranslationClient;
use App\Modules\Translations\Services\AiTranslationService;
use App\Modules\Translations\Services\TranslationContextService;
use App\Modules\Translations\Services\TranslationQuestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('it builds an xml prompt with required context fields', function () {
    $project = Project::factory()->create();
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('fr')],
        target_language_rules: [language_token('fr') => 'Follow the glossary.'],
        translation_rules: 'Global rules',
        translation_context: 'Product UI.',
    ));

    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'key' => 'users.signin',
        'context' => 'Used for signup button.',
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Register',
        'version' => 0,
    ]);

    $contextService = new class extends TranslationContextService {
        public function __construct()
        {
        }

        public function buildExamples(TranslationKey $translationKey, string $sourceLanguage, string $targetLanguage, string $sourceValue): array
        {
            return [
                'terms' => ['user'],
                'examples' => [
                    [
                        'source_key' => 'users.list',
                        'source_value' => 'All users',
                        'target_value' => 'Tous les utilisateurs',
                        'origin' => 'human',
                    ],
                ],
                'suggestions' => [],
            ];
        }
    };

    $client = new class extends AiTranslationClient {
        public array $prompts = [];

        public function __construct()
        {
        }

        public function translate(string $prompt, AiUsageContext $context, ?string $sourceText = null): string
        {
            $this->prompts[] = $prompt;
            return '{"translated_value":"S\'inscrire"}';
        }
    };

    $service = new AiTranslationService(
        projectSettingsService: app(ProjectSettingsService::class),
        languageTokenService: app(LanguageTokenService::class),
        languageCatalogService: app(LanguageCatalogService::class),
        translationValueRepository: new TranslationValueRepository(),
        translationContextService: $contextService,
        aiTranslationClient: $client,
        translationQuestionService: app(TranslationQuestionService::class),
    );

    $result = $service->translate($translationKey, language_token('fr'));

    expect($result['translated_value'])->toBe("S'inscrire");
    expect($client->prompts)->toHaveCount(1);

    $prompt = $client->prompts[0];
    expect($prompt)->toContain('<token>{"l":"en","f":null}</token>')
        ->and($prompt)->toContain('<bcp47_tag>en</bcp47_tag>')
        ->and($prompt)->toContain('<display_name>English</display_name>')
        ->and($prompt)->toContain('<target_language>')
        ->and($prompt)->toContain('<token>{"l":"fr","f":null}</token>')
        ->and($prompt)->toContain('<bcp47_tag>fr</bcp47_tag>')
        ->and($prompt)->toContain('<text_to_translate>Register</text_to_translate>')
        ->and($prompt)->toContain('Translation key: users.signin')
        ->and($prompt)->toContain("Translation rules: Global rules\n\nFollow the glossary.")
        ->and($prompt)->toContain('Project translation context: Product UI.')
        ->and($prompt)->toContain('Target language formality: neutral.')
        ->and($prompt)->toContain('Language-specific guidance (default unless overridden by Translation rules above):')
        ->and($prompt)->toContain('U+202F')
        ->and($prompt)->toContain('<usage file="translation-key" line="0"><![CDATA[Used for signup button.]]></usage>')
        ->and($prompt)->toContain('<example origin="human">')
        ->and($prompt)->toContain('<source_key>users.list</source_key>')
        ->and($prompt)->toContain('<target_value>Tous les utilisateurs</target_value>');
});

test('it retries once when the ai provider fails', function () {
    $project = Project::factory()->create();
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('fr')],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
    ));

    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'key' => 'users.signin',
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Register',
        'version' => 0,
    ]);

    $contextService = new class extends TranslationContextService {
        public function __construct()
        {
        }

        public function buildExamples(TranslationKey $translationKey, string $sourceLanguage, string $targetLanguage, string $sourceValue): array
        {
            return ['terms' => [], 'examples' => [], 'suggestions' => []];
        }
    };

    $client = new class extends AiTranslationClient {
        public int $calls = 0;

        public function __construct()
        {
        }

        public function translate(string $prompt, AiUsageContext $context, ?string $sourceText = null): string
        {
            $this->calls++;
            if ($this->calls === 1) {
                throw new \RuntimeException('Failure');
            }

            return '{"translated_value":"S\'inscrire"}';
        }
    };

    $service = new AiTranslationService(
        projectSettingsService: app(ProjectSettingsService::class),
        languageTokenService: app(LanguageTokenService::class),
        languageCatalogService: app(LanguageCatalogService::class),
        translationValueRepository: new TranslationValueRepository(),
        translationContextService: $contextService,
        aiTranslationClient: $client,
        translationQuestionService: app(TranslationQuestionService::class),
    );

    $service->translate($translationKey, language_token('fr'));

    expect($client->calls)->toBe(2);
});

test('it omits default language guidance for unaffected languages and Canadian French', function (string $targetTag) {
    $project = Project::factory()->create();
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token($targetTag)],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));

    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'key' => 'actions.save',
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Save',
        'version' => 0,
    ]);

    $contextService = new class extends TranslationContextService {
        public function __construct()
        {
        }

        public function buildExamples(TranslationKey $translationKey, string $sourceLanguage, string $targetLanguage, string $sourceValue): array
        {
            return ['terms' => [], 'examples' => [], 'suggestions' => []];
        }
    };

    $client = new class extends AiTranslationClient {
        public array $prompts = [];

        public function __construct()
        {
        }

        public function translate(string $prompt, AiUsageContext $context, ?string $sourceText = null): string
        {
            $this->prompts[] = $prompt;

            return '{"translated_value":"Speichern"}';
        }
    };

    $service = new AiTranslationService(
        projectSettingsService: app(ProjectSettingsService::class),
        languageTokenService: app(LanguageTokenService::class),
        languageCatalogService: app(LanguageCatalogService::class),
        translationValueRepository: new TranslationValueRepository(),
        translationContextService: $contextService,
        aiTranslationClient: $client,
        translationQuestionService: app(TranslationQuestionService::class),
    );

    $service->translate($translationKey, language_token($targetTag));

    expect($client->prompts)->toHaveCount(1)
        ->and($client->prompts[0])->not->toContain('Language-specific guidance');
})->with(['de-DE', 'fr-CA']);
