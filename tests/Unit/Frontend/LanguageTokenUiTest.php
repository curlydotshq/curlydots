<?php

use Illuminate\Support\Str;

test('project settings form delegates language UI and state logic to extracted modules', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/projects/components/ProjectSettingsForm.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');
    $scriptContents = Str::between($fileContents, '<script setup lang="ts">', '</script>');

    expect($templateContents)->toContain('<ProjectDefaultLanguageField');
    expect($templateContents)->toContain('<ProjectTranslatedLanguagesSection');
    expect($templateContents)->toContain('<ProjectTargetLanguageRulesField');
    expect($templateContents)->toContain('<ProjectAddLanguageDialog');
    expect($templateContents)->toContain('<ProjectRemoveLanguageDialog');
    expect($templateContents)->toContain('Global Translation Rules');
    expect($templateContents)->toContain('Global Translation Context');
    expect($templateContents)->toContain('Mode');
    expect($templateContents)->toContain('CDN Output Format');
    expect($templateContents)->toContain('<ProjectOutputTransformerField');
    expect($templateContents)->toContain('GitHub Repository');
    expect($templateContents)->toContain('PR creation');
    expect($templateContents)->toContain('id="automatic-pr-creation-label"');
    expect($templateContents)->toContain('GitHub Access Token');
    expect($templateContents)->toContain('GitHub Webhook Secret');
    expect($templateContents)->toContain('v-tooltip.top="GITHUB_WEBHOOK_SECRET_TOOLTIP"');
    expect($templateContents)->toContain('Open GitHub webhook settings');
    expect($templateContents)->toContain('Learn how to configure GitHub webhooks');
    expect($templateContents)->toContain('v-model="githubAccessTokenFieldValue"');
    expect($templateContents)->toContain('v-model="githubWebhookSecretFieldValue"');
    expect($templateContents)->toContain(':type="githubAccessTokenInputType"');
    expect($templateContents)->toContain(':type="githubWebhookSecretInputType"');
    expect($templateContents)->toContain("'github-token-preview-input': isShowingGithubTokenPreviewInField");
    expect($templateContents)->toContain("'github-token-preview-input': isShowingGithubWebhookSecretPreviewInField");
    expect($templateContents)->toContain('@focus="handleGithubAccessTokenFocus"');
    expect($templateContents)->toContain('@focus="handleGithubWebhookSecretFocus"');
    expect($templateContents)->toContain('@blur="handleGithubAccessTokenBlur"');
    expect($templateContents)->toContain('@blur="handleGithubWebhookSecretBlur"');
    expect($templateContents)->toContain('CLI Translations Directory');
    expect($templateContents)->not->toContain('CLI Parser</label>');
    expect($templateContents)->toContain('label="Delete stored token"');
    expect($templateContents)->toContain('@click="emit(\'deleteGithubAccessToken\')"');
    expect($templateContents)->toContain('Pull Request Output Transformer (TypeScript)');
    expect($templateContents)->toContain('id="cdn-output-format-label"');
    expect($templateContents)->toContain('aria-labelledby="cdn-output-format-label"');
    expect(strpos($templateContents, 'Global Translation Context'))
        ->toBeLessThan(strpos($templateContents, '<label id="project-mode-label">Mode</label>'));
    expect($scriptContents)->toContain('const githubAccessTokenPreview = computed');
    expect($scriptContents)->toContain('const githubWebhookSecretPreview = computed');
    expect($scriptContents)->toContain('const GITHUB_WEBHOOK_DOCS_URL = "https://docs.github.com/en/webhooks/using-webhooks/creating-webhooks"');
    expect($scriptContents)->toContain('const GITHUB_WEBHOOK_SECRET_TOOLTIP =');
    expect($scriptContents)->toContain('const githubWebhookSettingsUrl = computed');
    expect($scriptContents)->toContain('const isShowingGithubTokenPreviewInField = computed');
    expect($scriptContents)->toContain('const isShowingGithubWebhookSecretPreviewInField = computed');
    expect($scriptContents)->toContain('const canDeleteStoredGithubAccessToken = computed');
    expect($scriptContents)->toContain('const handleGithubAccessTokenFocus = (): void => {');
    expect($scriptContents)->toContain('const handleGithubWebhookSecretFocus = (): void => {');
    expect($scriptContents)->toContain('const handleGithubAccessTokenBlur = (): void => {');
    expect($scriptContents)->toContain('const handleGithubWebhookSecretBlur = (): void => {');
    expect($scriptContents)->toContain('useProjectSettingsForm');
    expect($scriptContents)->toContain('from "../logic/settings/useProjectSettingsForm"');
    expect($scriptContents)->toContain('formMode?: "create" | "update"');
    expect($scriptContents)->toContain('formMode: "update"');
    expect($scriptContents)->toContain('const isUpdateForm = computed');
    expect($scriptContents)->toContain('automaticPrCreationOptions,');
    expect($scriptContents)->toContain('autoLoadOutputTransformers: isUpdateForm');
    expect($scriptContents)->not->toContain('shouldShowCdnOutputFormat');
    expect($scriptContents)->not->toContain('storedCdnOutputTransformer');
    expect($scriptContents)->not->toContain('hasAutoGeneratedCdnOutputTransformer');
    expect($fileContents)->toContain('.github-token-preview-input {');
    expect($fileContents)->toContain('font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;');
});

test('project settings form derives advanced sections from a single create or update mode prop', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/projects/components/ProjectSettingsForm.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');

    expect($templateContents)->toContain('v-if="showCdn && isUpdateForm"');
    expect($templateContents)->toContain('v-if="props.showCdnOutputTransformer && showCdn && isCdnMode"');
    expect($templateContents)->toContain('v-if="showCdn && isUpdateForm && isPullRequestMode"');
    expect($templateContents)->not->toContain('v-if="shouldShowCdnOutputFormat"');
});

test('create project modal hides advanced settings sections and leaves CDN transformer for backend default', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/projects/components/CreateProjectModal.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');
    $scriptContents = Str::between($fileContents, '<script setup lang="ts">', '</script>');

    expect($templateContents)->toContain('form-mode="create"');

    expect($scriptContents)->toContain('mode: PROJECT_SETTINGS_MODES.Cdn');
    expect($scriptContents)->toContain('automatic_pr_creation: "never"');
    expect($scriptContents)->toContain('github_webhook_secret: ""');
    expect($scriptContents)->toContain('cli_translations_dir: "translations"');
    expect($scriptContents)->not->toContain('cli_parser:');
    expect($scriptContents)->toContain('cdn_output_format: "json"');
    expect($scriptContents)->toContain('cdn_output_transformer: ""');
    expect($scriptContents)->not->toContain('CDN output format is required.');
    expect($scriptContents)->not->toContain('GitHub repository is required.');
    expect($scriptContents)->not->toContain('Pull request output transformer is required.');
});

test('project settings page binds github token preview props using kebab-case attributes', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/projects/pages/ProjectSettingsPage.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');
    $scriptContents = Str::between($fileContents, '<script setup lang="ts">', '</script>');

    expect($templateContents)->toContain('form-mode="update"');
    expect($templateContents)->toContain(':github-access-token-preview="githubAccessTokenPreview"');
    expect($templateContents)->toContain(':github-webhook-secret-preview="githubWebhookSecretPreview"');
    expect($templateContents)->not->toContain(':githubAccessTokenPreview="githubAccessTokenPreview"');
    expect($templateContents)->not->toContain(':githubWebhookSecretPreview="githubWebhookSecretPreview"');
    expect($templateContents)->not->toContain(':stored-cdn-output-transformer="storedCdnOutputTransformer"');
    expect($templateContents)->not->toContain(':storedCdnOutputTransformer="storedCdnOutputTransformer"');
    expect($templateContents)->toContain(':output-transformer-templates="outputTransformerTemplates"');
    expect($templateContents)->toContain('@delete-github-access-token="openDeleteGithubAccessTokenDialog"');
    expect($templateContents)->toContain('<ProjectDeleteGithubAccessTokenDialog');
    expect($scriptContents)->not->toContain('const storedCdnOutputTransformer = ref("");');
    expect($scriptContents)->toContain('const outputTransformerTemplates = ref<ProjectOutputTransformerTemplates>');
    expect($scriptContents)->toContain('deleteProjectGithubAccessToken');
    expect($scriptContents)->toContain('const deleteGithubAccessToken = async (): Promise<void> => {');
});

test('successful project settings save resets secret editing state', function () {
    $formContents = file_get_contents(base_path('frontend/src/modules/projects/components/ProjectSettingsForm.vue'));
    $pageContents = file_get_contents(base_path('frontend/src/modules/projects/pages/ProjectSettingsPage.vue'));

    expect($formContents)->not->toBeFalse()
        ->and($pageContents)->not->toBeFalse();

    $formScriptContents = Str::between($formContents, '<script setup lang="ts">', '</script>');
    $pageTemplateContents = Str::between($pageContents, '<template>', '</template>');
    $pageScriptContents = Str::between($pageContents, '<script setup lang="ts">', '</script>');

    expect($formScriptContents)->toContain('secretEditingResetVersion?: number')
        ->and($formScriptContents)->toContain('() => props.secretEditingResetVersion')
        ->and($formScriptContents)->toContain('isEditingGithubAccessToken.value = false')
        ->and($formScriptContents)->toContain('isEditingGithubWebhookSecret.value = false')
        ->and($pageTemplateContents)->toContain(':secret-editing-reset-version="secretEditingResetVersion"')
        ->and($pageScriptContents)->toContain('const secretEditingResetVersion = ref(0)')
        ->and($pageScriptContents)->toContain('secretEditingResetVersion.value += 1');
});

test('github token deletion dialog requires explicit confirmation', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/projects/components/project-settings/ProjectDeleteGithubAccessTokenDialog.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');

    expect($templateContents)->toContain('header="Delete stored GitHub token"');
    expect($templateContents)->toContain('Automatic pull request creation will stop until you save a new token.');
    expect($templateContents)->toContain('action cannot be undone.');
    expect($templateContents)->toContain('label="Delete token"');
    expect($templateContents)->toContain('severity="danger"');
    expect($templateContents)->toContain('@click="emit(\'confirm\')"');
});

test('project settings form uses backend templates for pull request transformers only', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/projects/logic/settings/useProjectSettingsForm.ts'));

    expect($fileContents)->not->toBeFalse();

    expect($fileContents)->toContain('outputTransformerTemplates?: Readonly<Ref<ProjectOutputTransformerTemplates>>');
    expect($fileContents)->toContain('const outputTransformerTemplates = computed');
    expect($fileContents)->toContain('const template = outputTransformerTemplates.value.pull_request');
    expect($fileContents)->toContain('cdnOutputFormatOptions');
    expect($fileContents)->not->toContain('const CDN_OUTPUT_TRANSFORMER_TEMPLATES');
    expect($fileContents)->not->toContain('const PULL_REQUEST_OUTPUT_TRANSFORMER_TEMPLATE');
    expect($fileContents)->not->toContain('function getPullRequestFiles(');
    expect($fileContents)->not->toContain('function getOutputFiles(');
    expect($fileContents)->not->toContain('isCdnOutputFormat');
    expect($fileContents)->not->toContain('function quoteYamlValue(value: string): string {');
    expect($fileContents)->toContain('const autoGeneratedPullRequestOutputTransformer = ref<string | null>(null)');
    expect($fileContents)->not->toContain('autoGeneratedCdnOutputTransformer');
    expect($fileContents)->not->toContain('applyGeneratedCdnOutputTransformer');
    expect($fileContents)->toContain('const applyGeneratedPullRequestOutputTransformer = (): void => {');
    expect($fileContents)->toContain('const shouldAutoLoadOutputTransformers = computed');
    expect($fileContents)->toContain('applyGeneratedPullRequestOutputTransformer()');
    expect($fileContents)->not->toContain('hasAutoGeneratedCdnOutputTransformer');
    expect($fileContents)->not->toContain('storedCdnOutputTransformer');
});

test('default language field component renders searchable select with custom input fallback', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/projects/components/project-settings/ProjectDefaultLanguageField.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');

    expect($templateContents)->toContain('id="default-language-select-label"');
    expect($templateContents)->toContain('aria-labelledby="default-language-select-label"');
    expect($templateContents)->toContain(':autoFilterFocus="true"');
    expect($templateContents)->not->toContain('for="default-language-select"');
    expect($templateContents)->toContain('Enter custom language, e.g. Klingon');
    expect($templateContents)->toContain('@filter="handleFilter"');
    expect($templateContents)->toContain('@hide="emit(\'hide\')"');
});

test('translated language modal keeps formality guidance and custom-language path', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/projects/components/project-settings/ProjectAddLanguageDialog.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');

    expect($templateContents)->toContain('header="Add translated language"');
    expect($templateContents)->toContain('id="add-language-select"');
    expect($templateContents)->toContain('id="add-language-custom-input"');
    expect($templateContents)->toContain(':autoFilterFocus="true"');
    expect($templateContents)->toContain('A translated language defines one target language for this project.');
    expect($templateContents)->toContain("In some languages, it's common to differentiate between different formalities.");
});

test('translated language list section keeps add button below tag pills', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/projects/components/project-settings/ProjectTranslatedLanguagesSection.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');

    expect($templateContents)->toContain('class="translated-languages-tags"');
    expect($templateContents)->toContain('class="translated-languages-actions"');
    expect(strpos($templateContents, 'class="translated-languages-tags"'))
        ->toBeLessThan(strpos($templateContents, 'class="translated-languages-actions"'));
});

test('target language rules textarea keeps explicit labeling and form metadata', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/projects/components/project-settings/ProjectTargetLanguageRulesField.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');

    expect($templateContents)->toContain('id="target-language-rules-label"');
    expect($templateContents)->toContain('id="target-language-rules-input"');
    expect($templateContents)->toContain('name="target_language_rules"');
    expect($templateContents)->toContain(':aria-label="`Translation rules for ${languageNames[activeLanguage] ?? activeLanguage}`"');
});

test('language token renderer is reused in translated language list, remove modal, rules field, and translation rows', function () {
    $listContents = file_get_contents(base_path('frontend/src/modules/projects/components/project-settings/ProjectTranslatedLanguagesSection.vue'));
    $removeModalContents = file_get_contents(base_path('frontend/src/modules/projects/components/project-settings/ProjectRemoveLanguageDialog.vue'));
    $rulesContents = file_get_contents(base_path('frontend/src/modules/projects/components/project-settings/ProjectTargetLanguageRulesField.vue'));
    $translationRowContents = file_get_contents(base_path('frontend/src/modules/translations/components/TranslationRowEditor.vue'));

    expect($listContents)->not->toBeFalse();
    expect($removeModalContents)->not->toBeFalse();
    expect($rulesContents)->not->toBeFalse();
    expect($translationRowContents)->not->toBeFalse();

    expect($listContents)->toContain('<LanguageTokenLabel');
    expect($removeModalContents)->toContain('<LanguageTokenLabel');
    expect($rulesContents)->toContain('<LanguageTokenLabel');

    $translationTemplateContents = Str::between($translationRowContents, '<template>', '</template>');
    $translationScriptContents = Str::between($translationRowContents, '<script setup lang="ts">', '</script>');

    expect($translationTemplateContents)->toContain('<LanguageTokenLabel');
    expect($translationTemplateContents)->toContain(':token="translation.language_code"');
    expect($translationScriptContents)->toContain("import LanguageTokenLabel from '../../../components/LanguageTokenLabel.vue'");
});

test('custom language select path always normalizes user input to private-use tags', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/projects/languageTokens.ts'));

    expect($fileContents)->not->toBeFalse();
    expect($fileContents)->toContain(
        'const normalizeCustomOrBcp47Tag = (rawValue: string): string => normalizeCustomLanguageTag(rawValue)'
    );

    $customNormalizerContents = Str::between(
        $fileContents,
        'const normalizeCustomLanguageTag = (rawValue: string): string => {',
        'const normalizeCustomOrBcp47Tag = (rawValue: string): string => normalizeCustomLanguageTag(rawValue)',
    );

    expect($customNormalizerContents)->toContain('return `${CUSTOM_LANGUAGE_TAG_PREFIX}${rawValue}`');
    expect($customNormalizerContents)->not->toContain('replace(/[^a-z0-9]+/g, "-")');
    expect($customNormalizerContents)->not->toContain('toLowerCase()');
});

test('language token helper keeps canonical payload keys and descriptive parsed fields', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/projects/languageTokens.ts'));

    expect($fileContents)->not->toBeFalse();
    expect($fileContents)->toContain('languageTag: string');
    expect($fileContents)->toContain('formality: TokenFormality');
    expect($fileContents)->toContain('const LANGUAGE_TOKEN_LANGUAGE_TAG_KEY = "l"');
    expect($fileContents)->toContain('const LANGUAGE_TOKEN_FORMALITY_KEY = "f"');
    expect($fileContents)->toContain('[LANGUAGE_TOKEN_LANGUAGE_TAG_KEY]: normalizedTag');
    expect($fileContents)->toContain('[LANGUAGE_TOKEN_FORMALITY_KEY]: normalizedFormality');
    expect($fileContents)->not->toContain('languageTag: normalizedTag');
    expect($fileContents)->not->toContain('formality: normalizedFormality');
});
