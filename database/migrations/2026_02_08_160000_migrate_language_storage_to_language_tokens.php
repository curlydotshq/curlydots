<?php

use App\Modules\Projects\Enums\ProjectSettingKey;
use App\Modules\Projects\Services\LanguageTokenService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('translation_values', function (Blueprint $table) {
            $table->dropUnique('translation_values_unique');
            $table->dropIndex('translation_values_language_code_index');
            $table->dropIndex('translation_values_key_language_version_index');
            $table->dropIndex('translation_values_language_key_version_index');
        });

        Schema::table('translation_values', function (Blueprint $table) {
            $table->string('language_code', 191)->change();
        });

        $languageTokenService = app(LanguageTokenService::class);

        DB::table('translation_values')
            ->select(['id', 'language_code'])
            ->orderBy('id')
            ->chunkById(250, function ($rows) use ($languageTokenService): void {
                foreach ($rows as $row) {
                    if (! isset($row->id, $row->language_code) || ! is_string($row->language_code)) {
                        continue;
                    }

                    if (trim($row->language_code) === '') {
                        continue;
                    }

                    $normalizedLanguage = $languageTokenService->normalizeTokenOrLanguage($row->language_code);
                    if ($normalizedLanguage === $row->language_code) {
                        continue;
                    }

                    DB::table('translation_values')
                        ->where('id', $row->id)
                        ->update(['language_code' => $normalizedLanguage]);
                }
            });

        DB::table('project_settings')
            ->whereIn('setting_key', [
                ProjectSettingKey::DefaultLanguage->value,
                ProjectSettingKey::TranslatedLanguages->value,
                ProjectSettingKey::TargetLanguageRules->value,
            ])
            ->select(['id', 'setting_key', 'setting_value'])
            ->orderBy('id')
            ->chunkById(250, function ($rows) use ($languageTokenService): void {
                foreach ($rows as $row) {
                    if (! isset($row->id, $row->setting_key, $row->setting_value) || ! is_string($row->setting_key) || ! is_string($row->setting_value)) {
                        continue;
                    }

                    $nextValue = $row->setting_value;

                    if ($row->setting_key === ProjectSettingKey::DefaultLanguage->value) {
                        if (trim($row->setting_value) !== '') {
                            $nextValue = $languageTokenService->normalizeTokenOrLanguage($row->setting_value);
                        }
                    }

                    if ($row->setting_key === ProjectSettingKey::TranslatedLanguages->value) {
                        $decoded = json_decode($row->setting_value, true);
                        $languages = [];
                        if (is_array($decoded)) {
                            foreach ($decoded as $value) {
                                if (! is_string($value) || trim($value) === '') {
                                    continue;
                                }

                                $languages[] = $languageTokenService->normalizeTokenOrLanguage($value);
                            }
                        }

                        $nextValue = json_encode(array_values(array_unique($languages)), JSON_THROW_ON_ERROR);
                    }

                    if ($row->setting_key === ProjectSettingKey::TargetLanguageRules->value) {
                        $decoded = json_decode($row->setting_value, true);
                        $rules = [];
                        if (is_array($decoded)) {
                            foreach ($decoded as $language => $value) {
                                if (! is_string($language) || trim($language) === '') {
                                    continue;
                                }

                                $rules[$languageTokenService->normalizeTokenOrLanguage($language)] = is_string($value) ? $value : '';
                            }
                        }

                        $nextValue = json_encode($rules, JSON_THROW_ON_ERROR);
                    }

                    if ($nextValue === $row->setting_value) {
                        continue;
                    }

                    DB::table('project_settings')
                        ->where('id', $row->id)
                        ->update(['setting_value' => $nextValue]);
                }
            });

        $duplicateGroups = DB::table('translation_values')
            ->select([
                'translation_key_id',
                'language_code',
                'is_ai_translation',
                'version',
                DB::raw('MAX(id) as keep_id'),
                DB::raw('COUNT(*) as duplicate_count'),
            ])
            ->groupBy('translation_key_id', 'language_code', 'is_ai_translation', 'version')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicateGroups as $duplicateGroup) {
            DB::table('translation_values')
                ->where('translation_key_id', $duplicateGroup->translation_key_id)
                ->where('language_code', $duplicateGroup->language_code)
                ->where('is_ai_translation', $duplicateGroup->is_ai_translation)
                ->where('version', $duplicateGroup->version)
                ->where('id', '!=', $duplicateGroup->keep_id)
                ->delete();
        }

        Schema::table('translation_values', function (Blueprint $table) {
            $table->unique(['translation_key_id', 'language_code', 'is_ai_translation', 'version'], 'translation_values_unique');
            $table->index('language_code');
            $table->index(
                ['translation_key_id', 'language_code', 'version'],
                'translation_values_key_language_version_index',
            );
            $table->index(
                ['language_code', 'translation_key_id', 'version'],
                'translation_values_language_key_version_index',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('translation_values', function (Blueprint $table) {
            $table->dropUnique('translation_values_unique');
            $table->dropIndex('translation_values_language_code_index');
            $table->dropIndex('translation_values_key_language_version_index');
            $table->dropIndex('translation_values_language_key_version_index');
        });

        Schema::table('translation_values', function (Blueprint $table) {
            $table->string('language_code', 10)->change();

            $table->unique(['translation_key_id', 'language_code', 'is_ai_translation', 'version'], 'translation_values_unique');
            $table->index('language_code');
            $table->index(
                ['translation_key_id', 'language_code', 'version'],
                'translation_values_key_language_version_index',
            );
            $table->index(
                ['language_code', 'translation_key_id', 'version'],
                'translation_values_language_key_version_index',
            );
        });
    }
};
