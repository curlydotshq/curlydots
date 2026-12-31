<?php

namespace App\Modules\Projects\Services;

class PullRequestOutputTransformerTemplateService
{
    public function template(): string
    {
        return <<<'TS'
function getPullRequestFiles(
  translationsByLanguage: Record<string, Record<string, string>>,
  metadata: Record<string, unknown>,
): { filename: string; content: string }[] {
  return Object.entries(translationsByLanguage)
    .sort(([leftLanguage], [rightLanguage]) => leftLanguage.localeCompare(rightLanguage))
    .map(([language, translations]) => {
      const sortedTranslations = Object.fromEntries(
        Object.entries(translations).sort(([leftKey], [rightKey]) => leftKey.localeCompare(rightKey)),
      )

      return {
        filename: "translations/" + language + ".json",
        content: JSON.stringify(sortedTranslations),
      }
    })
}
TS;
    }
}
