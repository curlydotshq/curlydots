<?php

namespace App\Modules\Projects\Requests;

use App\Models\Project;
use App\Models\Team;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProjectRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $team = $this->resolvedTeam();
        $user = $this->user();

        if (! $team instanceof Team || $user === null) {
            return false;
        }

        return $team->isAdminOrOwner($user);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $team = $this->resolvedTeam();
        $teamId = $team?->id;
        $projectSlug = $this->route('project');

        $projectId = null;
        if ($teamId !== null && is_string($projectSlug)) {
            $projectId = Project::query()
                ->where('team_id', $teamId)
                ->where('slug', $projectSlug)
                ->value('id');
        }

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                $teamId !== null
                    ? Rule::unique('projects', 'name')->where('team_id', $teamId)->ignore($projectId)
                    : 'string',
            ],
            'expected_project_id' => ['sometimes', 'uuid'],
        ];
    }

    /**
     * Get custom error messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'A project name is required.',
            'name.max' => 'The project name must not exceed 255 characters.',
            'name.unique' => 'A project with this name already exists in this team.',
        ];
    }

    private function resolvedTeam(): ?Team
    {
        $team = $this->route('team');

        if ($team instanceof Team) {
            return $team;
        }

        if (is_string($team)) {
            return Team::query()->where('slug', $team)->first();
        }

        return null;
    }
}
