<?php

use Illuminate\Support\Str;

test('cli pair page uses all teams and renders user name inline with title', function (): void {
    $fileContents = file_get_contents(base_path('frontend/src/modules/cli/pages/CliPairPage.vue'));

    expect($fileContents)->not->toBeFalse();

    $templateContents = Str::between($fileContents, '<template>', '</template>');
    $scriptContents = Str::between($fileContents, '<script setup lang="ts">', '</script>');
    $styleContents = Str::between($fileContents, '<style scoped>', '</style>');

    expect($templateContents)->toContain('class="title-row"');
    expect($templateContents)->toContain('Approve CLI Pairing');
    expect($templateContents)->toContain('class="title-user-wrap"');
    expect($templateContents)->toContain('class="title-user"');
    expect($templateContents)->toContain('class="user-avatar user-avatar-small"');
    expect($templateContents)->toContain('class="user-avatar user-avatar-initials user-avatar-small"');
    expect($templateContents)->not->toContain('Signed in as');
    expect($templateContents)->toContain(':options="availableTeams"');
    expect($templateContents)->toContain('You must belong to at least one team to approve this pairing.');

    expect($scriptContents)->toContain('const availableTeams = computed(() => teamsStore.teams)');
    expect($scriptContents)->toContain('const hasAvailableTeams = computed(() => availableTeams.value.length > 0)');
    expect($scriptContents)->toContain("import Avatar from 'primevue/avatar'");
    expect($scriptContents)->toContain('const userInitials = computed(() => {');
    expect($scriptContents)->not->toContain('ownerTeams');

    expect($styleContents)->toContain('.title-row');
    expect($styleContents)->toContain('.title-user-wrap');
    expect($styleContents)->toContain('.title-user');
    expect($styleContents)->toContain('text-overflow: ellipsis;');
    expect($styleContents)->toContain('.user-avatar-small');
});
