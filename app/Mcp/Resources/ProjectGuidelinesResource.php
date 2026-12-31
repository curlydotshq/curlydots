<?php

namespace App\Mcp\Resources;

use App\Models\User;
use App\Modules\Projects\Services\ProjectResolver;
use App\Modules\Projects\Services\ProjectSettingsService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Support\UriTemplate;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

#[Name('project_guidelines')]
#[Title('Project Guidelines')]
#[Description('Default and target languages, project context, global translation rules and per-language instructions.')]
#[MimeType('application/json')]
class ProjectGuidelinesResource extends Resource implements HasUriTemplate
{
    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('curlydots://projects/{projectId}/guidelines');
    }

    public function handle(Request $request, ProjectResolver $projects, ProjectSettingsService $settings): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw ValidationException::withMessages(['uri' => 'Authentication required.']);
        }
        if (! $user->tokenCan('mcp:read')) {
            throw ValidationException::withMessages(['uri' => 'This token requires mcp:read.']);
        }
        $input = $request->validate(['projectId' => 'required|uuid']);
        try {
            $project = $projects->byId($user, $input['projectId']);

            return Response::json($settings->getForProject($project)->only(
                'default_language', 'translated_languages', 'translation_context', 'translation_rules', 'target_language_rules'
            )->toArray());
        } catch (ModelNotFoundException|UnprocessableEntityHttpException|\InvalidArgumentException) {
            throw ValidationException::withMessages(['uri' => 'Project guidelines unavailable.']);
        }
    }
}
