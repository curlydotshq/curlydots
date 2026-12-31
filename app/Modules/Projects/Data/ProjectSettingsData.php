<?php

namespace App\Modules\Projects\Data;

use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Projects\Enums\ProjectMode;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class ProjectSettingsData extends Data
{
    /** @var list<string> */
    public array $translated_languages;

    /** @var array<string, string> */
    public array $target_language_rules;

    /**
     * @param  list<string>  $translated_languages
     * @param  array<string, string>  $target_language_rules
     */
    public function __construct(
        public string $default_language,
        array $translated_languages,
        array $target_language_rules,
        public string $translation_rules,
        public string $translation_context,
        public string $cdn_output_format = 'json',
        public string $cdn_output_transformer = '',
        public int $mode = ProjectMode::Cdn->value,
        public string $github_repository = '',
        public string $github_base_branch = '',
        public string $automatic_pr_creation = AutomaticPrCreationMode::Never->value,
        public string $github_access_token = '',
        public string $github_access_token_preview = '',
        public string $github_webhook_secret = '',
        public string $github_webhook_secret_preview = '',
        public string $cli_translations_dir = 'translations',
        public string $cli_parser_file = '',
        public string $cli_extensions = '',
        public string $pr_output_transformer = '',
    ) {
        $this->translated_languages = $translated_languages;
        $this->target_language_rules = $target_language_rules;
    }
}
