<?php

namespace App\Modules\Dashboard\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class DashboardProjectStatusData extends Data
{
    /**
     * @param  list<string>  $translated_languages
     * @param  list<string>  $needs_setup_issues
     * @param  list<DashboardLanguageStatusData>  $languages
     */
    public function __construct(
        public string $project_id,
        public string $project_name,
        public string $project_slug,
        public string $team_slug,
        public string $team_name,
        public string $default_language,
        /** @var string[] */
        public array $translated_languages,
        public int $total_keys,
        public int $missing_translations,
        public bool $is_translating,
        public int $qa_errors,
        public int $qa_warnings,
        public bool $is_starting,
        /** @var list<string> */
        public array $needs_setup_issues,
        /** @var DashboardLanguageStatusData[] */
        public array $languages,
        public ?string $ai_translation_blocked_reason = null,
    ) {}
}
