<?php

use Illuminate\Support\Str;

test('translation row editor keeps ai and version in right aligned meta container', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/translations/components/TranslationRowEditor.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');
    expect($templateContents)->not->toBeEmpty();

    preg_match(
        '/<div class="translation-row-header">([\s\S]*?)<\/div>\s*<Textarea/s',
        $templateContents,
        $headerMatch
    );

    expect($headerMatch)->toHaveCount(2);

    $headerMarkup = $headerMatch[1];

    expect($headerMarkup)->toContain('<div class="translation-language">');
    expect($headerMarkup)->toContain('<div class="translation-meta">');
    expect($headerMarkup)->toContain('Version {{ displayVersion(translation.latest_version) }}');
    expect($headerMarkup)->toContain('<span v-if="translation.latest_is_ai_translation" class="translation-ai-label">AI</span>');

    preg_match('/<div class="translation-meta">([\s\S]*?)<\/div>/s', $headerMarkup, $metaBlockMatch);
    expect($metaBlockMatch)->toHaveCount(2);

    $metaBlockMarkup = $metaBlockMatch[1];
    $aiPosition = strpos($metaBlockMarkup, 'class="translation-ai-label"');
    $versionPosition = strpos($metaBlockMarkup, 'class="translation-version"');

    expect($aiPosition)->not->toBeFalse();
    expect($versionPosition)->not->toBeFalse();
    expect($aiPosition)->toBeLessThan($versionPosition);

    preg_match('/<div class="translation-language">([\s\S]*?)<\/div>/s', $headerMarkup, $languageBlockMatch);
    expect($languageBlockMatch)->toHaveCount(2);

    $languageBlockMarkup = $languageBlockMatch[1];
    expect($languageBlockMarkup)->not->toContain('class="translation-version"');
    expect($languageBlockMarkup)->not->toContain('class="translation-ai-label"');
});

test('translation row editor history link count uses non-current versions only', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/translations/components/TranslationRowEditor.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');
    expect($templateContents)->toContain('History ({{ translation.value_history.length }})');
    expect($templateContents)->not->toContain('History ({{ displayVersion(translation.latest_version) }})');
});

test('translation detail modal and sections use consistent top spacing contracts', function () {
    $modalFileContents = file_get_contents(base_path('frontend/src/modules/translations/components/TranslationDetailModal.vue'));
    $keySectionFileContents = file_get_contents(base_path('frontend/src/modules/translations/components/TranslationKeySection.vue'));
    $contextSectionFileContents = file_get_contents(base_path('frontend/src/modules/translations/components/TranslationContextSection.vue'));

    expect($modalFileContents)->not->toBeFalse();
    expect($keySectionFileContents)->not->toBeFalse();
    expect($contextSectionFileContents)->not->toBeFalse();

    $modalStyleContents = Str::between($modalFileContents, '<style scoped>', '</style>');
    expect($modalStyleContents)->not->toBeEmpty();

    preg_match('/\.detail-body\s*\{([\s\S]*?)\}/', $modalStyleContents, $detailBodyBlockMatch);
    expect($detailBodyBlockMatch)->toHaveCount(2);
    expect($detailBodyBlockMatch[1])->toContain('display: flex;');
    expect($detailBodyBlockMatch[1])->toContain('flex-direction: column;');
    expect($detailBodyBlockMatch[1])->toContain('gap: 1.5rem;');

    preg_match('/\.detail-section h4\s*\{([\s\S]*?)\}/', $modalStyleContents, $modalHeadingBlockMatch);
    expect($modalHeadingBlockMatch)->toHaveCount(2);
    expect($modalHeadingBlockMatch[1])->toContain('margin: 0;');

    $keyStyleContents = Str::between($keySectionFileContents, '<style scoped>', '</style>');
    expect($keyStyleContents)->not->toBeEmpty();
    preg_match('/\.detail-section\s*\{([\s\S]*?)\}/', $keyStyleContents, $keyDetailSectionBlockMatch);
    expect($keyDetailSectionBlockMatch)->toHaveCount(2);
    expect($keyDetailSectionBlockMatch[1])->toContain('display: flex;');
    expect($keyDetailSectionBlockMatch[1])->toContain('flex-direction: column;');
    expect($keyDetailSectionBlockMatch[1])->toContain('gap: 0.5rem;');
    preg_match('/\.detail-section h4\s*\{([\s\S]*?)\}/', $keyStyleContents, $keyHeadingBlockMatch);
    expect($keyHeadingBlockMatch)->toHaveCount(2);
    expect($keyHeadingBlockMatch[1])->toContain('margin: 0;');

    $contextStyleContents = Str::between($contextSectionFileContents, '<style scoped>', '</style>');
    expect($contextStyleContents)->not->toBeEmpty();
    preg_match('/\.detail-section\s*\{([\s\S]*?)\}/', $contextStyleContents, $contextDetailSectionBlockMatch);
    expect($contextDetailSectionBlockMatch)->toHaveCount(2);
    expect($contextDetailSectionBlockMatch[1])->toContain('display: flex;');
    expect($contextDetailSectionBlockMatch[1])->toContain('flex-direction: column;');
    expect($contextDetailSectionBlockMatch[1])->toContain('gap: 0.5rem;');
    preg_match('/\.detail-section h4\s*\{([\s\S]*?)\}/', $contextStyleContents, $contextHeadingBlockMatch);
    expect($contextHeadingBlockMatch)->toHaveCount(2);
    expect($contextHeadingBlockMatch[1])->toContain('margin: 0;');
});

test('translations page composes extracted list and detail modal components', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/translations/pages/TranslationsPage.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');
    expect($templateContents)->toContain('<TranslationsListView');
    expect($templateContents)->toContain('<TranslationDetailModal');
    expect($templateContents)->toContain(':detail-error-message="detailErrorMessage"');
    expect($templateContents)->not->toContain('<DataTable');
    expect($templateContents)->not->toContain('<Dialog');
});

test('translation detail modal renders backend-provided error message', function () {
    $modalFileContents = file_get_contents(base_path('frontend/src/modules/translations/components/TranslationDetailModal.vue'));
    $pageFileContents = file_get_contents(base_path('frontend/src/modules/translations/pages/TranslationsPage.vue'));

    expect($modalFileContents)->not->toBeFalse();
    expect($pageFileContents)->not->toBeFalse();

    $modalTemplateContents = Str::between($modalFileContents, '<template>', '</template>');
    expect($modalTemplateContents)->toContain('{{ detailErrorMessage }}');
    expect($modalTemplateContents)->not->toContain('Failed to load translation details </Message>');

    $modalScriptContents = Str::between($modalFileContents, '<script setup lang="ts">', '</script>');
    expect($modalScriptContents)->toContain('detailErrorMessage: string');

    $pageScriptContents = Str::between($pageFileContents, '<script setup lang="ts">', '</script>');
    expect($pageScriptContents)->toContain('const detailErrorMessage = ref("Failed to load translation details")');
    expect($pageScriptContents)->toContain('const extractApiErrorMessage = async (error: unknown, fallback: string): Promise<string> => {');
    expect($pageScriptContents)->toContain('detailErrorMessage.value = await extractApiErrorMessage(error, "Failed to load translation details")');
});

test('translations list view clear search uses dedicated click handler', function () {
    $fileContents = file_get_contents(base_path('frontend/src/modules/translations/components/TranslationsListView.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');
    expect($templateContents)->toContain('<Button label="Clear search" severity="secondary" @click="handleClearSearchClick" />');
    expect($templateContents)->not->toContain("@click=\"\n            emit('update:searchQuery', '')");

    $scriptContents = Str::between($fileContents, '<script setup lang="ts">', '</script>');
    expect($scriptContents)->toContain('const handleClearSearchClick = (): void => {');
    expect($scriptContents)->toContain("emit('update:searchQuery', '')");
    expect($scriptContents)->toContain("emit('clear-search')");
});
