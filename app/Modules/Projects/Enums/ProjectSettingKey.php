<?php

namespace App\Modules\Projects\Enums;

enum ProjectSettingKey: string
{
    case Mode = 'mode';
    case DefaultLanguage = 'default_language';
    case TranslatedLanguages = 'translated_languages';
    case TargetLanguageRules = 'target_language_rules';
    case TranslationRules = 'translation_rules';
    case TranslationContext = 'translation_context';
    case CdnOutputFormat = 'cdn_output_format';
    case CdnOutputTransformer = 'cdn_output_transformer';
    case GithubRepository = 'github_repository';
    case GithubBaseBranch = 'github_base_branch';
    case AutomaticPrCreation = 'automatic_pr_creation';
    case GithubAccessToken = 'github_access_token';
    case GithubWebhookSecret = 'github_webhook_secret';
    case CliTranslationsDir = 'cli_translations_dir';
    case CliParserFile = 'cli_parser_file';
    case CliExtensions = 'cli_extensions';
    case PullRequestOutputTransformer = 'pr_output_transformer';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $key): string => $key->value,
            self::cases(),
        );
    }

    /**
     * @return list<string>
     */
    public static function requiredValues(): array
    {
        return [
            self::DefaultLanguage->value,
            self::TranslatedLanguages->value,
            self::TargetLanguageRules->value,
            self::TranslationRules->value,
            self::TranslationContext->value,
            self::CdnOutputFormat->value,
        ];
    }
}
