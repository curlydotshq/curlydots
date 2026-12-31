<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use App\Modules\Dashboard\Services\DashboardService;
use App\Modules\Translations\Services\ProjectTranslationQuestionService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('get_project_status')]
#[Description('Show coverage percentages, missing counts, active translation, setup issues and the number of open questions about ambiguous texts.')]
class GetProjectStatusTool extends ProjectTool
{
    public function __construct(private DashboardService $dashboard, private ProjectTranslationQuestionService $questions) {}

    protected function execute(Request $request, Project $project): array
    {
        $status = $this->dashboard->projectStatus($project)->toArray();
        $total = $status['total_keys'] * count($status['languages']);
        $status['coverage_percent'] = $this->coverage($total, $status['missing_translations']);
        foreach ($status['languages'] as $index => $language) {
            $status['languages'][$index]['coverage_percent'] = $this->coverage($language['total_keys'], $language['missing_keys']);
        }

        $status['open_questions'] = $this->questions->openCount($project);

        return $status;
    }

    private function coverage(int $total, int $missing): float
    {
        return $total === 0 ? 0 : round(100 * ($total - $missing) / $total, 2);
    }
}
