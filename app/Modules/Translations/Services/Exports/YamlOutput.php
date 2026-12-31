<?php

namespace App\Modules\Translations\Services\Exports;

use Symfony\Component\Yaml\Yaml;

class YamlOutput extends TranslationExportBase
{
    /**
     * @param array<string, string> $translations
     */
    protected function serialize(array $translations): string
    {
        ksort($translations);

        return Yaml::dump($translations, 2, 2);
    }

    protected function formatExtension(): string
    {
        return 'yaml';
    }
}
