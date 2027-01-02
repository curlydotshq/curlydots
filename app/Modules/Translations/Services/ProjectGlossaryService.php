<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Data\GlossaryEntryData;
use App\Modules\Translations\Data\GlossarySenseData;
use App\Modules\Translations\Enums\GlossaryEntryOrigin;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Models\TranslationGlossary;
use App\Modules\Translations\Models\TranslationGlossaryEntry;
use App\Modules\Translations\Models\TranslationQaFinding;
use App\Modules\Translations\Services\Qa\TranslationQaService;
use Closure;
use Collator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Shows people the glossary of a project, generated answers and their own entries in one
 * list, and takes their decisions. Generated answers are never changed: an edited or
 * deleted one gets a TranslationGlossaryEntry that replaces it.
 */
class ProjectGlossaryService
{
    public const PER_PAGE = 25;

    public function __construct(private ProjectSettingsService $settings, private LocalTermExtractor $localTermExtractor) {}

    /**
     * @return LengthAwarePaginator<int, GlossaryEntryData>
     */
    public function list(Project $project, ?string $search, ?string $targetLanguage, ?GlossaryEntryOrigin $origin, int $page): LengthAwarePaginator
    {
        $rows = $this->entries($project, $targetLanguage);
        $needle = UserGlossary::normalize($search ?? '');
        $rows = array_filter($rows, fn (GlossaryEntryData $row): bool => ($origin === null || $row->origin === $origin->value)
            && ($needle === '' || $this->contains($row, $needle)));

        $collator = new Collator('root');
        $collator->setStrength(Collator::SECONDARY);
        usort($rows, static fn (GlossaryEntryData $first, GlossaryEntryData $second): int => $collator->compare($first->term, $second->term)
            ?: [$first->target_language, $first->source_language] <=> [$second->target_language, $second->source_language]);

        return new LengthAwarePaginator(array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE), count($rows), self::PER_PAGE, $page);
    }

    /**
     * @return array<string, GlossaryEntryData>
     */
    public function entries(Project $project, ?string $targetLanguage): array
    {
        $languages = $targetLanguage === null ? [] : ['target_language' => $targetLanguage];
        $rows = [];

        foreach (TranslationGlossary::query()->where(['project_id' => $project->id, ...$languages])->get() as $glossary) {
            foreach ($glossary->terms as $term => $answer) {
                if (is_array($answer)) {
                    $rows[$this->rowKey($glossary->source_language, $glossary->target_language, (string) $term)] = $this->generatedData($glossary, (string) $term, $answer);
                }
            }
        }

        foreach (TranslationGlossaryEntry::query()->where(['project_id' => $project->id, ...$languages])->get() as $entry) {
            $key = $this->rowKey($entry->source_language, $entry->target_language, $entry->term);

            if ($entry->senses === null) {
                unset($rows[$key]);
            } else {
                $rows[$key] = $this->entryData($entry, $entry->senses);
            }
        }

        return $rows;
    }

    /**
     * The entry a terminology finding is about. The finding only keeps the agreed wording, so
     * there is none once the entry has another wording.
     *
     * @param  array<string, GlossaryEntryData>  $entries  of the finding's target language
     */
    public function entryFor(TranslationQaFinding $finding, array $entries): ?GlossaryEntryData
    {
        if ($finding->check_type !== TranslationQaCheck::TerminologyInconsistency || $finding->expected === null) {
            return null;
        }

        $sourceText = UserGlossary::normalize($this->localTermExtractor->visibleText($finding->sourceValue->translation_value));

        $wordings = [];

        foreach ($entries as $key => $entry) {
            if ($entry->source_language === $finding->sourceValue->language_code && UserGlossary::mentions($sourceText, UserGlossary::normalize($entry->term))) {
                $translations = array_map(static fn (GlossarySenseData $sense): string => trim($sense->translation), $entry->senses);
                $wordings[$key] = array_unique(array_filter($translations, static fn (string $translation): bool => $translation !== ''));
            }
        }

        $isExpected = static fn (array $translations): bool => Str::limit(implode(' / ', $translations), TranslationQaService::MAX_VALUE_LENGTH) === $finding->expected;
        // A finding about a wrong choice only names the wordings the translation does not use.
        $key = array_find_key($wordings, $isExpected)
            ?? array_find_key($wordings, static fn (array $translations): bool => $isExpected(array_intersect($translations, explode(' / ', $finding->expected))));

        return $key === null ? null : $entries[$key];
    }

    /**
     * @param  list<array{translation: string, meaning: string|null}>  $senses
     */
    public function create(Project $project, string $sourceLanguage, string $targetLanguage, string $term, array $senses): GlossaryEntryData
    {
        $languages = $this->settings->getOrderedLanguages($project);

        foreach (['source_language' => $sourceLanguage, 'target_language' => $targetLanguage] as $field => $language) {
            if (! in_array($language, $languages, true)) {
                throw ValidationException::withMessages([$field => 'Choose one of the languages of this project.']);
            }
        }

        return $this->change($project, fn (): GlossaryEntryData => $this->write($project, $sourceLanguage, $targetLanguage, $term, $senses, false));
    }

    /**
     * @param  list<array{translation: string, meaning: string|null}>  $senses
     */
    public function update(Project $project, string $sourceLanguage, string $targetLanguage, string $originalTerm, string $term, array $senses): GlossaryEntryData
    {
        return $this->change($project, function () use ($project, $sourceLanguage, $targetLanguage, $originalTerm, $term, $senses): GlossaryEntryData {
            $this->ensureExists($project, $sourceLanguage, $targetLanguage, $originalTerm);
            $keepsTerm = UserGlossary::normalize($originalTerm) === UserGlossary::normalize($term);
            $entry = $this->write($project, $sourceLanguage, $targetLanguage, $term, $senses, $keepsTerm);

            if (! $keepsTerm) {
                $this->remove($project, $sourceLanguage, $targetLanguage, $originalTerm);
            }

            return $entry;
        });
    }

    public function delete(Project $project, string $sourceLanguage, string $targetLanguage, string $term): void
    {
        $this->change($project, function () use ($project, $sourceLanguage, $targetLanguage, $term): void {
            $this->ensureExists($project, $sourceLanguage, $targetLanguage, $term);
            $this->remove($project, $sourceLanguage, $targetLanguage, $term);
        });
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $change
     * @return TResult
     */
    private function change(Project $project, Closure $change): mixed
    {
        return DB::transaction(static function () use ($project, $change): mixed {
            Project::query()->lockForUpdate()->findOrFail($project->id);

            return $change();
        });
    }

    /**
     * @param  list<array{translation: string, meaning: string|null}>  $senses
     */
    private function write(Project $project, string $sourceLanguage, string $targetLanguage, string $term, array $senses, bool $mayReplace): GlossaryEntryData
    {
        $entry = $this->entry($project, $sourceLanguage, $targetLanguage, $term);

        if (! $mayReplace && $entry?->senses !== null) {
            throw ValidationException::withMessages(['term' => 'The glossary already has an entry for this term and language. Edit that one instead.']);
        }

        $entry ??= new TranslationGlossaryEntry(['project_id' => $project->id, 'source_language' => $sourceLanguage, 'target_language' => $targetLanguage]);
        $entry->fill(['term' => $term, 'senses' => $senses])->save();

        return $this->entryData($entry, $senses);
    }

    /**
     * Leaves a mark where a generated answer exists, so that it neither returns nor is generated again.
     */
    private function remove(Project $project, string $sourceLanguage, string $targetLanguage, string $term): void
    {
        $entry = $this->entry($project, $sourceLanguage, $targetLanguage, $term);

        if (! $this->isGenerated($project, $sourceLanguage, $targetLanguage, $term)) {
            $entry?->delete();

            return;
        }

        $entry ??= new TranslationGlossaryEntry(['project_id' => $project->id, 'source_language' => $sourceLanguage, 'target_language' => $targetLanguage, 'term' => $term]);
        $entry->fill(['senses' => null])->save();
    }

    private function ensureExists(Project $project, string $sourceLanguage, string $targetLanguage, string $term): void
    {
        $entry = $this->entry($project, $sourceLanguage, $targetLanguage, $term);

        if ($entry === null ? ! $this->isGenerated($project, $sourceLanguage, $targetLanguage, $term) : $entry->senses === null) {
            throw (new ModelNotFoundException)->setModel(TranslationGlossaryEntry::class);
        }
    }

    private function entry(Project $project, string $sourceLanguage, string $targetLanguage, string $term): ?TranslationGlossaryEntry
    {
        return TranslationGlossaryEntry::query()->firstWhere([
            'project_id' => $project->id,
            'source_language' => $sourceLanguage,
            'target_language' => $targetLanguage,
            'term_hash' => TranslationGlossaryEntry::termHash($term),
        ]);
    }

    private function isGenerated(Project $project, string $sourceLanguage, string $targetLanguage, string $term): bool
    {
        $terms = TranslationGlossary::query()->firstWhere([
            'project_id' => $project->id,
            'source_language' => $sourceLanguage,
            'target_language' => $targetLanguage,
        ])->terms ?? [];
        $wanted = UserGlossary::normalize($term);

        foreach (array_filter($terms, is_array(...)) as $generated => $_) {
            if (UserGlossary::normalize((string) $generated) === $wanted) {
                return true;
            }
        }

        return false;
    }

    private function rowKey(string $sourceLanguage, string $targetLanguage, string $term): string
    {
        return implode("\0", [$sourceLanguage, $targetLanguage, UserGlossary::normalize($term)]);
    }

    private function contains(GlossaryEntryData $row, string $needle): bool
    {
        $texts = [$row->term];
        foreach ($row->senses as $sense) {
            array_push($texts, $sense->translation, $sense->meaning ?? '');
        }

        return str_contains(UserGlossary::normalize(implode("\n", $texts)), $needle);
    }

    /**
     * @param  array{translation: string, meaning: string|null, alternatives?: list<array{translation: string, meaning: string|null}>}  $answer
     */
    private function generatedData(TranslationGlossary $glossary, string $term, array $answer): GlossaryEntryData
    {
        return $this->data($glossary->source_language, $glossary->target_language, $term, GlossaryEntryOrigin::Generated, [
            ['translation' => $answer['translation'], 'meaning' => $answer['meaning']],
            ...$answer['alternatives'] ?? [],
        ]);
    }

    /**
     * @param  list<array{translation: string, meaning: string|null}>  $senses
     */
    private function entryData(TranslationGlossaryEntry $entry, array $senses): GlossaryEntryData
    {
        return $this->data($entry->source_language, $entry->target_language, $entry->term, GlossaryEntryOrigin::User, $senses);
    }

    /**
     * @param  list<array{translation: string, meaning: string|null}>  $senses
     */
    private function data(string $sourceLanguage, string $targetLanguage, string $term, GlossaryEntryOrigin $origin, array $senses): GlossaryEntryData
    {
        return new GlossaryEntryData($sourceLanguage, $targetLanguage, $term, $origin->value, array_map(
            static fn (array $sense): GlossarySenseData => new GlossarySenseData($sense['translation'], $sense['meaning']),
            $senses,
        ));
    }
}
