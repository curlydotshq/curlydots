<?php

use Illuminate\Support\Str;

test('api tokens detail modal shows team scope for api tokens and project scope for cli sessions', function (): void {
    $fileContents = file_get_contents(base_path('frontend/src/modules/settings/pages/ApiTokensPage.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');
    $scriptContents = Str::between($fileContents, '<script setup lang="ts">', '</script>');

    expect($templateContents)->toContain('<strong>{{ scopeLabel }}</strong>');
    expect($templateContents)->toContain('<span>{{ scopeValue }}</span>');
    expect($templateContents)->toContain('Manage team-scoped API tokens for the CLI.');
    expect($templateContents)->toContain('<label for="token-team">Team</label>');
    expect($templateContents)->toContain('id="token-team"');
    expect($templateContents)->toContain('placeholder="Choose a team"');
    expect($templateContents)->toContain(':invalid="!!fieldErrors.team_id"');
    expect($templateContents)->toContain('<small v-if="fieldErrors.team_id" class="error-text">{{ fieldErrors.team_id }}</small>');
    expect($scriptContents)->toContain("const selectedTeamId = ref<string | null>(null)");
    expect($scriptContents)->toContain("type TokenErrors = Partial<Record<'name' | 'team_id', string>>");
    expect($scriptContents)->toContain("team_id: selectedTeamId.value");
    expect($scriptContents)->toContain("team_id: data.errors.team_id?.[0]");
    expect($scriptContents)->toContain("selectedToken.value?.type === 'cli_session' ? 'Project:' : 'Team:'");
    expect($scriptContents)->toContain("if (token.type === 'cli_session') {");
    expect($scriptContents)->toContain("return token.team?.name || token.project?.name || 'N/A'");
});
