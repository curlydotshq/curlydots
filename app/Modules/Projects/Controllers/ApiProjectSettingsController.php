<?php

namespace App\Modules\Projects\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Modules\Projects\Data\ProjectOutputTransformerTemplatesData;
use App\Modules\Projects\Data\ProjectReferenceData;
use App\Modules\Projects\Data\ProjectSettingsShowResponseData;
use App\Modules\Projects\Data\ProjectSettingsUpdateResponseData;
use App\Modules\Projects\Requests\TestProjectGithubConnectionRequest;
use App\Modules\Projects\Requests\UpdateProjectSettingsRequest;
use App\Modules\Projects\Services\GithubConnectionTestService;
use App\Modules\Projects\Services\ProjectResolver;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Projects\Services\ProjectSettingsTransformerValidationService;
use App\Modules\Projects\Services\PullRequestOutputTransformerTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ApiProjectSettingsController extends Controller
{
    public function __construct(private ProjectResolver $projects) {}

    public function show(Request $request, Team $team, string $project, ProjectSettingsService $projectSettingsService): ProjectSettingsShowResponseData
    {
        $projectModel = $this->projects->bySlugs($request->user(), $team->slug, $project);

        $settings = $projectSettingsService->getForProject($projectModel);

        return new ProjectSettingsShowResponseData(
            data: $settings,
            project: new ProjectReferenceData(
                id: $projectModel->public_id,
                name: $projectModel->name,
                slug: $projectModel->slug,
            ),
            output_transformer_templates: $this->outputTransformerTemplates(),
        );
    }

    public function update(
        UpdateProjectSettingsRequest $request,
        Team $team,
        string $project,
        ProjectSettingsService $projectSettingsService,
        ProjectSettingsTransformerValidationService $projectSettingsTransformerValidationService,
    ): ProjectSettingsUpdateResponseData {
        $projectModel = $this->projects->bySlugs($request->user(), $team->slug, $project);

        /** @var array{mode?: int, default_language: string, translated_languages: list<string>, target_language_rules?: array<string, string>, translation_rules: string, translation_context: string, cdn_output_format?: string, cdn_output_transformer?: string, github_repository?: string, github_base_branch?: string, automatic_pr_creation?: string, github_access_token?: string, github_webhook_secret?: string, cli_translations_dir?: string, cli_parser_file?: string, cli_extensions?: string, pr_output_transformer?: string} $validated */
        $validated = $request->validated();
        $effectiveSettings = array_key_exists('mode', $validated)
            ? $validated
            : [...$validated, 'mode' => $projectSettingsService->getForProject($projectModel)->mode];
        $projectSettingsTransformerValidationService->validateForUpdate(
            project: $projectModel,
            team: $team,
            settings: $effectiveSettings,
        );

        $settings = $projectSettingsService->update($projectModel, $validated);

        return new ProjectSettingsUpdateResponseData(
            data: $settings,
            project: new ProjectReferenceData(
                id: $projectModel->public_id,
                name: $projectModel->name,
                slug: $projectModel->slug,
            ),
            output_transformer_templates: $this->outputTransformerTemplates(),
            message: 'Project settings updated successfully.',
        );
    }

    public function destroyGithubAccessToken(
        Request $request,
        Team $team,
        string $project,
        ProjectSettingsService $projectSettingsService,
    ): ProjectSettingsUpdateResponseData {
        $projectModel = $this->projects->bySlugs($request->user(), $team->slug, $project);

        $projectSettingsService->deleteGithubAccessTokenForProject($projectModel);

        return new ProjectSettingsUpdateResponseData(
            data: $projectSettingsService->getForProject($projectModel),
            project: new ProjectReferenceData(
                id: $projectModel->public_id,
                name: $projectModel->name,
                slug: $projectModel->slug,
            ),
            output_transformer_templates: $this->outputTransformerTemplates(),
            message: 'GitHub access token deleted successfully.',
        );
    }

    public function testGithubConnection(
        TestProjectGithubConnectionRequest $request,
        Team $team,
        string $project,
        ProjectSettingsService $projectSettingsService,
        GithubConnectionTestService $githubConnectionTestService,
    ): JsonResponse {
        $projectModel = $this->projects->bySlugs($request->user(), $team->slug, $project);
        $savedSettings = $projectSettingsService->getForProject($projectModel);

        /** @var array{github_repository?: ?string, github_base_branch?: ?string, github_access_token?: ?string} $validated */
        $validated = $request->validated();

        $repository = array_key_exists('github_repository', $validated) && trim((string) $validated['github_repository']) !== ''
            ? trim((string) $validated['github_repository'])
            : trim($savedSettings->github_repository);
        $baseBranch = array_key_exists('github_base_branch', $validated) && trim((string) $validated['github_base_branch']) !== ''
            ? trim((string) $validated['github_base_branch'])
            : trim($savedSettings->github_base_branch);
        $draftToken = array_key_exists('github_access_token', $validated)
            ? trim((string) $validated['github_access_token'])
            : '';
        $accessToken = $draftToken !== ''
            ? $draftToken
            : ($projectSettingsService->getGithubAccessTokenForProject($projectModel) ?? '');

        $missingErrors = [];
        if ($repository === '') {
            $missingErrors['github_repository'] = ['GitHub repository is required to test the connection.'];
        }
        if ($baseBranch === '') {
            $missingErrors['github_base_branch'] = ['GitHub base branch is required to test the connection.'];
        }
        if ($accessToken === '') {
            $missingErrors['github_access_token'] = ['GitHub access token is required to test the connection.'];
        }

        if ($missingErrors !== []) {
            throw ValidationException::withMessages($missingErrors);
        }

        $result = $githubConnectionTestService->test($repository, $baseBranch, $accessToken);

        return response()->json($result->toArray(), 200);
    }

    private function outputTransformerTemplates(): ProjectOutputTransformerTemplatesData
    {
        $pullRequestOutputTransformerTemplateService = app(PullRequestOutputTransformerTemplateService::class);

        return new ProjectOutputTransformerTemplatesData(
            pull_request: $pullRequestOutputTransformerTemplateService->template(),
        );
    }
}
