<?php

use Illuminate\Support\Str;

function benchmarkFrontendFile(string $relativePath): string
{
    $contents = file_get_contents(base_path('frontend/src/'.$relativePath));

    expect($contents)->not->toBeFalse();

    return (string) $contents;
}

test('benchmarks page is registered as a team scoped route and sidebar link', function () {
    $router = benchmarkFrontendFile('router.ts');
    $sidebar = benchmarkFrontendFile('components/AppSidebar.vue');

    expect($router)->toContain('import BenchmarksPage from "./modules/benchmarks/pages/BenchmarksPage.vue"');
    expect($router)->toContain('name: "team-benchmarks"');
    expect($router)->toContain('path: "benchmarks"');
    expect($sidebar)->toContain('label: "Benchmarks"');
    expect($sidebar)->toContain('route: `/t/${teamSlug}/benchmarks`');
});

test('benchmarks are only offered to superadmins in the frontend', function () {
    $router = benchmarkFrontendFile('router.ts');
    $sidebar = benchmarkFrontendFile('components/AppSidebar.vue');
    $authStore = benchmarkFrontendFile('modules/auth/stores/auth.ts');
    $access = benchmarkFrontendFile('modules/auth/access.ts');

    $benchmarkRoute = Str::betweenFirst($router, 'name: "team-benchmarks"', 'name: "project-translations"');
    expect($benchmarkRoute)->toContain('superadmin: true');

    $guard = Str::after($router, 'router.beforeEach');
    expect($guard)->toContain('superadminRedirect(to.meta, authStore.user)');
    expect(strpos($guard, 'await authStore.fetchUser()'))->toBeLessThan(strpos($guard, 'superadminRedirect('));
    expect(strpos($guard, 'if (to.meta.auth && !isAuthenticated)'))->toBeLessThan(strpos($guard, 'superadminRedirect('));

    expect(Str::before(Str::after($sidebar, 'if (authStore.isSuperadmin) {'), '}'))->toContain('label: "Benchmarks"');
    expect($authStore)->toContain('isSuperadmin: (state): boolean => isSuperadminUser(state.user)');
    expect($access)->toContain('user?.is_superadmin === true');
});

test('benchmark vue components stay below 400 lines', function () {
    $files = glob(base_path('frontend/src/modules/benchmarks/{components,pages}/*.vue'), GLOB_BRACE);

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        $lineCount = count(file($file));
        expect($lineCount)->toBeLessThan(400, basename($file)." has {$lineCount} lines");
    }
});

test('benchmarks page composes tabs from extracted panels and a separate run drawer', function () {
    $template = Str::between(benchmarkFrontendFile('modules/benchmarks/pages/BenchmarksPage.vue'), '<template>', '</template>');

    expect($template)->toContain('<Tab value="datasets">Datasets</Tab>');
    expect($template)->toContain('<Tab value="pipelines">Pipelines</Tab>');
    expect($template)->toContain('<Tab value="runs">Runs</Tab>');
    expect($template)->toContain('<DatasetsPanel');
    expect($template)->toContain('<PipelinesPanel');
    expect($template)->toContain('<RunsPanel');
    expect($template)->toContain('<RunDetailDrawer');
    expect($template)->not->toContain('<DataTable');
});

test('runs only start from an explicit run button and polling is limited to runs with open cases', function () {
    $startDialog = benchmarkFrontendFile('modules/benchmarks/components/StartRunDialog.vue');
    $workspace = benchmarkFrontendFile('modules/benchmarks/logic/useBenchmarkWorkspace.ts');
    $drawer = benchmarkFrontendFile('modules/benchmarks/components/RunDetailDrawer.vue');
    $overview = benchmarkFrontendFile('modules/benchmarks/logic/overview.ts');

    expect($startDialog)->toContain('label="Run benchmark"');
    expect($startDialog)->toContain('@click="handleSubmit"');
    expect(substr_count($startDialog, 'startRun('))->toBe(1);
    expect(Str::between($startDialog, 'const handleSubmit', '};'))->toContain('startRun(');

    expect($workspace)->toContain('usePolling(hasRunsToPoll, reloadRuns)');
    expect($workspace)->toContain('runs.value.some((run) => runNeedsPolling(run))');
    expect($workspace)->toContain('controller?.abort()');
    expect($overview)->toContain('run.status === "pending" || run.status === "running"');
    expect($overview)->toContain('run.summary.status_counts.pending + run.summary.status_counts.processing > 0');
    expect($drawer)->toContain('usePolling(() => props.runId !== null && run.value !== null && runNeedsPolling(run.value), load)');
    expect($drawer)->toContain('v-if="isRunActive(run)" label="Cancel run"');
});

test('blind mode is shared page state for the runs list, run drawer and comparison', function () {
    $page = Str::between(benchmarkFrontendFile('modules/benchmarks/pages/BenchmarksPage.vue'), '<template>', '</template>');
    $runsPanel = benchmarkFrontendFile('modules/benchmarks/components/RunsPanel.vue');
    $drawer = benchmarkFrontendFile('modules/benchmarks/components/RunDetailDrawer.vue');

    expect(substr_count($page, 'v-model:blind="isBlind"'))->toBe(2);
    expect($runsPanel)->toContain('defineModel<boolean>("blind", { default: false })');
    expect($runsPanel)->toContain(':is-blind="isBlind"');
    expect($drawer)->toContain('defineModel<boolean>("blind", { default: false })');
    expect($drawer)->toContain(':is-blind="hidesPipelineIdentity"');
    expect($drawer)->not->toContain('const isBlind = ref(false)');
});

test('review ui only allows reference approval for acceptable decisions', function () {
    $reviewLogic = benchmarkFrontendFile('modules/benchmarks/logic/reviewDraft.ts');
    $dialog = benchmarkFrontendFile('modules/benchmarks/components/ResultReviewDialog.vue');

    expect($reviewLogic)->toContain('draft.decision === "acceptable" && Boolean(result?.case_still_exists)');
    expect($dialog)->toContain(':disabled="!canApproveReference(draft, result)"');
    expect($dialog)->toContain('aesthetic preference, not a defect');
});

test('mobile sidebar renders in the right mode on first paint and can be dismissed', function () {
    $mediaQuery = benchmarkFrontendFile('composables/useMediaQuery.ts');
    $layout = benchmarkFrontendFile('layouts/AppLayout.vue');
    $sidebar = Str::between(benchmarkFrontendFile('components/AppSidebar.vue'), '<template>', '</template>');

    expect($mediaQuery)->toContain('const matches = ref(readMediaQueryMatch(query))');
    expect($mediaQuery)->toContain('mediaQuery.addEventListener("change", updateMatches)');
    expect($mediaQuery)->toContain('mediaQuery.removeEventListener("change", updateMatches)');
    expect($layout)->toContain(":key=\"isMobile ? 'mobile-sidebar' : 'desktop-sidebar'\"");
    expect($sidebar)->toContain(':dismissable="modal"');
    expect($sidebar)->toContain('aria-label="Close menu"');
    expect(base_path('frontend/e2e/benchmarks.test.mjs'))->toBeFile();
});

test('cases open in one modal with inline reference actions instead of expanding rows', function () {
    $table = benchmarkFrontendFile('modules/benchmarks/components/DatasetCasesTable.vue');
    $dialog = benchmarkFrontendFile('modules/benchmarks/components/CaseDetailDialog.vue');
    $card = benchmarkFrontendFile('modules/benchmarks/components/CaseReferenceCard.vue');

    expect($table)->not->toContain('expanded-rows');
    expect($table)->not->toContain('#expansion');
    expect($table)->not->toContain('expander');
    expect($table)->not->toContain('ReferenceEditDialog');
    expect($table)->toContain('@row-click');
    expect($table)->toContain('`Open case ${data.external_id}`');
    expect($table)->toContain('@click.stop');
    expect($table)->toContain('<CaseDetailDialog');
    expect($dialog)->toContain('label="Add alternative"');
    expect($dialog)->not->toContain('<ReferenceEditDialog');
    expect($card)->toContain('label="Confirm remove"');

    foreach ([$table, $dialog, $card] as $contents) {
        expect($contents)->not->toContain('v-html');
    }
});

test('benchmark logic has node behaviour tests wired into an npm script', function () {
    $packageJson = json_decode((string) file_get_contents(base_path('frontend/package.json')), true, 512, JSON_THROW_ON_ERROR);
    $logicTests = (string) file_get_contents(base_path('frontend/tests/benchmarkLogic.test.mjs'));

    expect($packageJson['scripts']['test'] ?? null)->toBe('node --experimental-strip-types --test tests/*.test.mjs');
    expect($logicTests)->toContain('from "node:test"');
    expect($logicTests)->toContain('../src/modules/benchmarks/logic/reviewDraft.ts');
    expect($logicTests)->toContain('../src/modules/benchmarks/logic/pipelineDraft.ts');
});

test('benchmark frontend never handles provider credentials and labels unknown cost honestly', function () {
    $files = glob(base_path('frontend/src/modules/benchmarks/{*,*/*}.{ts,vue}'), GLOB_BRACE);

    expect(count($files))->toBeGreaterThan(10);

    foreach ($files as $file) {
        $contents = (string) file_get_contents($file);
        expect(Str::lower($contents))->not->toContain('api_key');
        expect(Str::lower($contents))->not->toContain('apikey');
    }

    $format = benchmarkFrontendFile('modules/benchmarks/logic/format.ts');
    expect($format)->toContain('return "Unknown"');
    expect($format)->not->toContain('confidence');
    expect($format)->not->toContain('probability');
});
