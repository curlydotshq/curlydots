<?php

namespace App\Modules\Translations\Repositories;

use App\Modules\Translations\Jobs\ExportProjectLanguageToCdnJob;
use App\Modules\Translations\Models\TranslationKey;

class TranslationKeyRepository
{
    /**
     * Update the context of a translation key.
     *
     * @param  TranslationKey  $translationKey  The translation key to update
     * @param  string  $context  The new context value
     * @return TranslationKey The updated translation key
     */
    public function updateContext(TranslationKey $translationKey, string $context): TranslationKey
    {
        $translationKey->context = $context;
        $translationKey->save();

        return $translationKey;
    }

    /**
     * Delete a translation key.
     *
     * Associated translation values are cascade-deleted by the database.
     *
     * @param  TranslationKey  $translationKey  The translation key to delete
     */
    public function delete(TranslationKey $translationKey): void
    {
        $projectId = $translationKey->project_id;
        $languages = $translationKey->translationValues()
            ->distinct()
            ->pluck('language_code')
            ->all();

        $translationKey->delete();

        foreach ($languages as $languageCode) {
            ExportProjectLanguageToCdnJob::schedule($projectId, (string) $languageCode);
        }
    }
}
