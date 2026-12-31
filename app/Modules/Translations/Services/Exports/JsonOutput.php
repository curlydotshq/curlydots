<?php

namespace App\Modules\Translations\Services\Exports;

class JsonOutput extends TranslationExportBase
{
    /**
     * @param array<string, string> $translations
     */
    protected function serialize(array $translations): string
    {
        ksort($translations);

        return json_encode($translations, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    protected function formatExtension(): string
    {
        return 'json';
    }
}
