<?php

use App\Modules\AiCredentials\Controllers\ApiTeamAiProviderKeyController;
use App\Modules\AiCredentials\Middleware\RequireBrowserSession;
use App\Modules\AiUsage\Controllers\ApiAiUsageReportController;
use App\Modules\AiUsage\Controllers\ApiTeamAiUsageController;
use App\Modules\Auth\Controllers\ApiAuthenticatedUserController;
use App\Modules\Auth\Controllers\ApiConnectedAccountController;
use App\Modules\Auth\Controllers\ApiPasswordSetupController;
use App\Modules\Auth\Controllers\ApiSocialLoginController;
use App\Modules\Auth\Controllers\ApiTokenController;
use App\Modules\Auth\Controllers\ApiTwoFactorSetupController;
use App\Modules\Auth\Controllers\ApiUserProfileSettingsController;
use App\Modules\Auth\Controllers\SocialLoginController;
use App\Modules\Benchmarks\Controllers\ApiBenchmarkDatasetController;
use App\Modules\Benchmarks\Controllers\ApiBenchmarkPipelineController;
use App\Modules\Benchmarks\Controllers\ApiBenchmarkReviewController;
use App\Modules\Benchmarks\Controllers\ApiBenchmarkRunController;
use App\Modules\Billing\Controllers\ApiContractDeclarationController;
use App\Modules\Billing\Controllers\ApiStarterCreditController;
use App\Modules\Billing\Controllers\ApiTeamBillingController;
use App\Modules\Billing\Controllers\StripeWebhookController;
use App\Modules\CliAuth\Controllers\Api\ApiTokenController as CliApiTokenController;
use App\Modules\CliAuth\Controllers\Api\CliAuthStatusController;
use App\Modules\CliAuth\Controllers\Api\CliPairingController;
use App\Modules\CliAuth\Controllers\Api\CliProjectsController;
use App\Modules\CliAuth\Controllers\Web\PairingApprovalController;
use App\Modules\Contact\Controllers\ApiContactMessageController;
use App\Modules\Dashboard\Controllers\ApiDashboardController;
use App\Modules\Projects\Controllers\ApiLanguageCatalogController;
use App\Modules\Projects\Controllers\ApiProjectController;
use App\Modules\Projects\Controllers\ApiProjectSettingsController;
use App\Modules\Teams\Controllers\ApiTeamController;
use App\Modules\Teams\Controllers\ApiTeamInvitationController;
use App\Modules\Teams\Controllers\ApiTeamMemberController;
use App\Modules\Translations\Controllers\Api\TranslationInitialImportController;
use App\Modules\Translations\Controllers\Api\TranslationKeyUploadController;
use App\Modules\Translations\Controllers\ApiGithubWebhookController;
use App\Modules\Translations\Controllers\ApiProjectGlossaryController;
use App\Modules\Translations\Controllers\ApiProjectTranslationQuestionsController;
use App\Modules\Translations\Controllers\ApiProjectTranslationsController;
use App\Modules\Translations\Controllers\ApiProjectTranslationSyncRunController;
use App\Modules\Translations\Controllers\ApiTeamGithubLogsController;
use App\Modules\Translations\Controllers\ApiTranslationQaFindingController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| These routes are loaded by the RouteServiceProvider and are assigned
| the "api" middleware group. They are prefixed with /api.
|
*/

Route::post('/tokens', [ApiTokenController::class, 'store'])
    ->middleware('throttle:10,1');

Route::delete('/tokens/current', [ApiTokenController::class, 'destroy'])
    ->middleware('auth:sanctum');

Route::post('/stripe/webhook', [StripeWebhookController::class, 'handleWebhook'])
    ->middleware('billing.enabled')
    ->name('cashier.webhook');

Route::get('/billing/prices', [ApiTeamBillingController::class, 'prices'])->middleware(['billing.enabled', 'throttle:60,1'])->name('billing.prices');

// Withdrawal and cancellation of paid contracts, reachable without login
Route::get('/contracts', [ApiContractDeclarationController::class, 'available'])->middleware('billing.enabled')->name('billing.contracts.available');
Route::middleware(['billing.enabled', 'throttle:10,1'])->prefix('/contracts')->group(function () {
    Route::post('/withdraw', [ApiContractDeclarationController::class, 'withdraw'])->name('billing.contracts.withdraw');
    Route::post('/cancel', [ApiContractDeclarationController::class, 'cancel'])->name('billing.contracts.cancel');
    Route::post('/confirm', [ApiContractDeclarationController::class, 'confirm'])->name('billing.contracts.confirm');
});

Route::middleware(['auth:sanctum', 'token.ability'])->get('/user', [ApiAuthenticatedUserController::class, 'show']);

Route::get('/auth/social', [ApiSocialLoginController::class, 'show']);

Route::get('/invitations/{invitation:uuid}', [ApiTeamInvitationController::class, 'show'])
    ->whereUuid('invitation');

Route::post('/github/webhooks', [ApiGithubWebhookController::class, 'store'])
    ->middleware('throttle:60,1');

Route::post('/contact-messages', [ApiContactMessageController::class, 'store'])
    ->middleware('throttle:contact-messages');

// Credentials and sign-in details. No API token may manage them, or it could grant itself more access.
Route::middleware(['auth:sanctum', RequireBrowserSession::class])->group(function () {
    Route::get('/cli/api-tokens', [CliApiTokenController::class, 'index']);
    Route::post('/cli/api-tokens', [CliApiTokenController::class, 'store']);
    Route::patch('/cli/api-tokens/{token:public_id}/revoke', [CliApiTokenController::class, 'revoke']);
    Route::patch('/cli/api-tokens/{token:public_id}/reactivate', [CliApiTokenController::class, 'reactivate']);
    Route::delete('/cli/api-tokens/{token:public_id}', [CliApiTokenController::class, 'destroy']);

    Route::patch('/user/profile/email', [ApiUserProfileSettingsController::class, 'updateEmail']);
    Route::put('/user/profile/password', [ApiUserProfileSettingsController::class, 'updatePassword']);
    Route::post('/user/password-setup-link', [ApiPasswordSetupController::class, 'store'])->middleware('throttle:6,1');
    Route::delete('/user/two-factor-setup', [ApiTwoFactorSetupController::class, 'destroy']);
});

Route::middleware(['auth:sanctum', 'token.ability:mcp:write,translation-sync:run', 'team.member'])
    ->post('/teams/{team:slug}/projects/{project}/translation-sync-runs', [ApiProjectTranslationSyncRunController::class, 'store']);

Route::middleware(['auth:sanctum', 'token.ability'])->group(function () {
    Route::get('/dashboard', [ApiDashboardController::class, 'show']);
    Route::get('/admin/ai-usage', [ApiAiUsageReportController::class, 'show'])->middleware('can:viewAiUsageReport');
    Route::get('/languages', [ApiLanguageCatalogController::class, 'index']);

    Route::patch('/user/profile/name', [ApiUserProfileSettingsController::class, 'updateName'])->middleware('token.ability:*');
    Route::patch('/user/profile/notifications', [ApiUserProfileSettingsController::class, 'updateNotifications'])->middleware('token.ability:*');

    Route::get('/user/connected-accounts', [ApiConnectedAccountController::class, 'index']);
    Route::post('/user/connected-accounts/{provider}', [SocialLoginController::class, 'connect'])
        ->middleware(['auth:web', 'password.confirm']);
    Route::delete('/user/connected-accounts/{provider}', [ApiConnectedAccountController::class, 'destroy'])
        ->middleware(['auth:web', 'password.confirm']);

    Route::get('/user/starter-credit', [ApiStarterCreditController::class, 'show'])->middleware('billing.enabled');

    // Teams
    Route::get('/teams', [ApiTeamController::class, 'index']);
    Route::post('/teams', [ApiTeamController::class, 'store'])->middleware('token.ability:*');

    // Team-scoped routes
    Route::prefix('/teams/{team:slug}')
        ->middleware('team.member')
        ->group(function () {
            Route::patch('/', [ApiTeamController::class, 'update'])->middleware(['token.ability:*', 'team.owner']);

            // Ending a team or a membership takes a person in a browser, never a token
            Route::middleware(RequireBrowserSession::class)->withoutMiddleware('token.ability')->group(function () {
                Route::post('/leave', [ApiTeamMemberController::class, 'leave']);

                Route::middleware('team.owner')->group(function () {
                    Route::get('/deletion-readiness', [ApiTeamController::class, 'deletionReadiness']);
                    Route::delete('/', [ApiTeamController::class, 'destroy']);
                });
            });

            Route::get('/members', [ApiTeamMemberController::class, 'index']);

            // Deciding who has access takes more than the authority to edit projects
            Route::middleware('token.ability:*')->group(function () {
                Route::delete('/members/{member}', [ApiTeamMemberController::class, 'destroy']);
                Route::patch('/members/{member}/role', [ApiTeamMemberController::class, 'updateRole']);
                Route::delete('/members/invitations/{invitation:uuid}', [ApiTeamInvitationController::class, 'destroy']);

                Route::middleware('team.owner')->group(function () {
                    Route::post('/members/invitations', [ApiTeamInvitationController::class, 'store']);
                    Route::post('/members/invitations/{invitation:uuid}/resend', [ApiTeamInvitationController::class, 'resend']);
                });
            });

            Route::get('/usage', [ApiTeamAiUsageController::class, 'show']);

            Route::prefix('/logs')->group(function () {
                Route::get('/github-webhooks', [ApiTeamGithubLogsController::class, 'webhooks']);
                Route::get('/translation-sync-runs', [ApiTeamGithubLogsController::class, 'syncRuns']);
            });

            // Billing (hosted version only)
            Route::prefix('/billing')->middleware(['billing.enabled', RequireBrowserSession::class])->group(function () {
                Route::get('/', [ApiTeamBillingController::class, 'show']);
                Route::get('/tax-rates/{country}', [ApiTeamBillingController::class, 'taxRate'])->where('country', '[A-Z]{2}')->middleware('throttle:30,1');

                Route::middleware('team.owner')->group(function () {
                    Route::get('/details', [ApiTeamBillingController::class, 'details']);
                    Route::put('/details', [ApiTeamBillingController::class, 'updateDetails']);
                    Route::post('/plan-checkout', [ApiTeamBillingController::class, 'startPlanCheckout']);
                    Route::post('/credit-checkout', [ApiTeamBillingController::class, 'startCreditCheckout']);
                    Route::post('/portal', [ApiTeamBillingController::class, 'openPortal']);
                    Route::get('/contracts/{number}/invoice', [ApiTeamBillingController::class, 'contractInvoice']);
                    Route::get('/subscription/cancellation', [ApiTeamBillingController::class, 'previewCancellation']);
                    Route::post('/subscription/cancel', [ApiTeamBillingController::class, 'cancelSubscription']);
                    Route::post('/subscription/resume', [ApiTeamBillingController::class, 'resumeSubscription']);
                });
            });

            // The team's own AI provider key
            Route::get('/ai-provider-key', [ApiTeamAiProviderKeyController::class, 'show']);

            Route::middleware(['team.owner', RequireBrowserSession::class])->withoutMiddleware('token.ability')->group(function () {
                Route::put('/ai-provider-key', [ApiTeamAiProviderKeyController::class, 'store'])
                    ->middleware('throttle:10,1');
                Route::delete('/ai-provider-key', [ApiTeamAiProviderKeyController::class, 'destroy']);
                Route::get('/ai-provider-key/models', [ApiTeamAiProviderKeyController::class, 'models']);
                Route::put('/ai-provider-key/model', [ApiTeamAiProviderKeyController::class, 'updateModel']);
            });

            // Projects
            Route::get('/projects', [ApiProjectController::class, 'index']);
            Route::post('/projects', [ApiProjectController::class, 'store']);
            Route::patch('/projects/{project}', [ApiProjectController::class, 'update'])
                ->middleware('token.ability:*');
            Route::delete('/projects/{project}', [ApiProjectController::class, 'destroy'])
                ->middleware(RequireBrowserSession::class)
                ->withoutMiddleware('token.ability');

            Route::get('/projects/{project}/settings', [ApiProjectSettingsController::class, 'show']);
            Route::put('/projects/{project}/settings', [ApiProjectSettingsController::class, 'update']);
            Route::delete('/projects/{project}/settings/github-access-token', [ApiProjectSettingsController::class, 'destroyGithubAccessToken']);
            Route::post('/projects/{project}/settings/github-connection-test', [ApiProjectSettingsController::class, 'testGithubConnection'])
                ->middleware([RequireBrowserSession::class, 'throttle:10,1'])
                ->withoutMiddleware('token.ability');

            // Questions the translation model asked
            Route::prefix('/projects/{project}/questions')->group(function () {
                Route::get('/', [ApiProjectTranslationQuestionsController::class, 'index']);
                Route::get('/count', [ApiProjectTranslationQuestionsController::class, 'count']);

                Route::middleware(RequireBrowserSession::class)->withoutMiddleware('token.ability')->whereUuid('question')->group(function () {
                    Route::post('/{question}/answer', [ApiProjectTranslationQuestionsController::class, 'answer']);
                    Route::post('/{question}/dismiss', [ApiProjectTranslationQuestionsController::class, 'dismiss']);
                    Route::post('/{question}/undo', [ApiProjectTranslationQuestionsController::class, 'undo']);
                });
            });

            Route::patch('/projects/{project}/qa-findings/{finding}', [ApiTranslationQaFindingController::class, 'update'])
                ->middleware(RequireBrowserSession::class)->withoutMiddleware('token.ability')->whereUuid('finding');
            Route::post('/projects/{project}/qa-findings/retranslate', [ApiTranslationQaFindingController::class, 'retranslate'])
                ->middleware(RequireBrowserSession::class)->withoutMiddleware('token.ability');

            // Wording for recurring terms. A term is found by its languages and text, as generated ones have no ID.
            Route::prefix('/projects/{project}/glossary')->group(function () {
                Route::get('/', [ApiProjectGlossaryController::class, 'index']);

                Route::middleware(RequireBrowserSession::class)->withoutMiddleware('token.ability')->group(function () {
                    Route::post('/', [ApiProjectGlossaryController::class, 'store']);
                    Route::put('/', [ApiProjectGlossaryController::class, 'update']);
                    Route::delete('/', [ApiProjectGlossaryController::class, 'destroy']);
                });
            });

            // Translation benchmarks
            Route::prefix('/benchmarks')->middleware('can:accessBenchmarks')->group(function () {
                Route::get('/setup', [ApiBenchmarkRunController::class, 'setup']);

                Route::get('/datasets', [ApiBenchmarkDatasetController::class, 'index']);
                Route::post('/datasets', [ApiBenchmarkDatasetController::class, 'store']);
                Route::post('/datasets/import', [ApiBenchmarkDatasetController::class, 'import']);
                Route::get('/datasets/{dataset}', [ApiBenchmarkDatasetController::class, 'show']);
                Route::post('/datasets/{dataset}/import', [ApiBenchmarkDatasetController::class, 'importInto']);
                Route::post('/datasets/{dataset}/cases', [ApiBenchmarkDatasetController::class, 'storeCase']);
                Route::post('/datasets/{dataset}/cases/{case}/references', [ApiBenchmarkDatasetController::class, 'storeReference']);
                Route::post('/datasets/{dataset}/cases/{case}/references/{reference}/verify', [ApiBenchmarkDatasetController::class, 'verifyReference']);
                Route::put('/datasets/{dataset}/cases/{case}/references/{reference}', [ApiBenchmarkDatasetController::class, 'updateReference']);
                Route::delete('/datasets/{dataset}/cases/{case}/references/{reference}', [ApiBenchmarkDatasetController::class, 'destroyReference']);

                Route::get('/pipelines', [ApiBenchmarkPipelineController::class, 'index']);
                Route::post('/pipelines', [ApiBenchmarkPipelineController::class, 'store']);
                Route::put('/pipelines/{pipeline}', [ApiBenchmarkPipelineController::class, 'update']);
                Route::delete('/pipelines/{pipeline}', [ApiBenchmarkPipelineController::class, 'destroy']);

                Route::get('/runs', [ApiBenchmarkRunController::class, 'index']);
                Route::post('/runs', [ApiBenchmarkRunController::class, 'store']);
                Route::get('/runs/compare', [ApiBenchmarkRunController::class, 'compare']);
                Route::get('/runs/{run}', [ApiBenchmarkRunController::class, 'show']);
                Route::get('/runs/{run}/export', [ApiBenchmarkRunController::class, 'export']);
                Route::post('/runs/{run}/cancel', [ApiBenchmarkRunController::class, 'cancel']);
                Route::post('/runs/{run}/results/{result}/reviews', [ApiBenchmarkReviewController::class, 'store']);
            });
        });

    // Fetching the pending invitation issues the secret that accepts it, so it is not a read
    Route::middleware('token.ability:*')->group(function () {
        Route::get('/invitations/pending', [ApiTeamInvitationController::class, 'pending']);
        Route::post('/invitations/{invitation:uuid}/accept', [ApiTeamInvitationController::class, 'accept']);
        Route::post('/invitations/{invitation:uuid}/deny', [ApiTeamInvitationController::class, 'deny']);
    });
});

Route::middleware('cli.token')
    ->get('/cli/auth/status', [CliAuthStatusController::class, 'show'])
    ->name('cli.auth.status');

Route::middleware('cli.token')
    ->get('/cli/projects', [CliProjectsController::class, 'index'])
    ->name('cli.projects.index');

// Translation Keys. Personal access tokens may hold the scopes of CLI tokens instead of the MCP abilities.
Route::middleware(['cli.token:,sanctum', 'token.ability:mcp:read,translations:read,translations:write'])
    ->get('/projects/{project}/translation-keys', [TranslationKeyUploadController::class, 'index'])
    ->name('cli.translation-keys.index');
Route::middleware(['cli.token:translations:write,sanctum', 'token.ability:mcp:write,translations:write'])->group(function () {
    Route::post('/projects/{project}/translation-keys', [TranslationKeyUploadController::class, 'store'])
        ->name('cli.translation-keys.store');
    Route::post('/projects/{project}/translation-keys/translate', [TranslationKeyUploadController::class, 'translate'])
        ->name('cli.translation-keys.translate');
    Route::delete('/projects/{project}/translation-keys', [TranslationKeyUploadController::class, 'destroy'])
        ->name('cli.translation-keys.destroy');
    Route::post('/projects/{project}/translations/initial-import', [TranslationInitialImportController::class, 'store'])
        ->name('cli.translations.initial-import');
});

Route::middleware(['cli.token:translations:write,sanctum', 'team.member'])
    ->prefix('/teams/{team:slug}')
    ->group(function () {
        // Translation Keys (project-scoped)
        Route::middleware('token.ability:mcp:read,translations:read,translations:write')->group(function () {
            Route::get('/projects/{project}/translations', [ApiProjectTranslationsController::class, 'index']);
            Route::get('/projects/{project}/translations/{translationKey}', [ApiProjectTranslationsController::class, 'show']);
        });
        Route::middleware('token.ability:mcp:write,translations:write')->group(function () {
            Route::post('/projects/{project}/translations/translate', [ApiProjectTranslationsController::class, 'translate']);
            Route::post('/projects/{project}/translations/{translationKey}/values', [ApiProjectTranslationsController::class, 'storeValues']);
            Route::delete('/projects/{project}/translations/{translationKey}', [ApiProjectTranslationsController::class, 'destroy']);
        });
    });

Route::prefix('/cli')->group(function () {
    Route::post('/pairings', [CliPairingController::class, 'store'])
        ->middleware('throttle:cli-pairings.store')
        ->name('cli.pairings.store');

    Route::get('/pairings/{code}', [CliPairingController::class, 'show'])
        ->middleware('throttle:cli-pairings.show')
        ->name('cli.pairings.show');

    Route::post('/pairings/{code}/cancel', [CliPairingController::class, 'cancel'])
        ->middleware('throttle:cli-pairings.cancel')
        ->name('cli.pairings.cancel');

    Route::post('/pair/decision', [PairingApprovalController::class, 'store'])
        ->middleware(['auth:sanctum', RequireBrowserSession::class])
        ->name('cli.pair.decision');

    Route::get('/pair/{code}/status', [PairingApprovalController::class, 'status'])
        ->middleware(['auth:sanctum', RequireBrowserSession::class, 'throttle:cli-pair.status'])
        ->name('cli.pair.status');
});
