<?php

namespace App\Modules\Benchmarks\Services;

use App\Models\Team;
use App\Models\User;
use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Every dataset change bumps the version and is recorded in the changelog. Imports
 * never overwrite existing cases; reference texts can be edited or removed by a
 * person, with the previous record kept in the changelog. Runs keep their own snapshots.
 *
 * @phpstan-import-type NormalizedCase from BenchmarkDatasetImporter
 */
class BenchmarkDatasetService
{
    public const MAX_REFERENCES = 10;

    public const MAX_REFERENCE_LENGTH = 10000;

    public function __construct(private readonly BenchmarkDatasetImporter $importer) {}

    /**
     * @param  array{name: string, description?: string|null, source_url?: string|null, license?: string|null, provenance?: string|null}  $attributes
     * @param  list<NormalizedCase>  $cases
     */
    public function create(Team $team, User $user, array $attributes, array $cases = []): BenchmarkDataset
    {
        return DB::transaction(function () use ($team, $user, $attributes, $cases): BenchmarkDataset {
            $dataset = BenchmarkDataset::create([
                'team_id' => $team->id,
                'name' => $attributes['name'],
                'description' => $attributes['description'] ?? null,
                'source_url' => $attributes['source_url'] ?? null,
                'license' => $attributes['license'] ?? null,
                'provenance' => $attributes['provenance'] ?? null,
                'version' => 1,
                'changelog' => [$this->changelogEntry(1, 'created', sprintf('Dataset created with %d case(s).', count($cases)), $user)],
            ]);

            $this->insertCases($dataset, $cases, 'import', $user);

            return $dataset;
        });
    }

    /**
     * @param  array<string, string|null>  $formAttributes
     */
    public function importNew(Team $team, User $user, string $content, string $format, array $formAttributes): BenchmarkDataset
    {
        $parsed = $this->importer->parse($content, $format);
        $attributes = $this->importer->validateDatasetMetadata(array_merge(
            $parsed['dataset'],
            array_filter($formAttributes, static fn (?string $value): bool => $value !== null && trim($value) !== ''),
        ));

        return $this->create($team, $user, $attributes, $parsed['cases']);
    }

    /**
     * @return array{dataset: BenchmarkDataset, added: int}
     */
    public function importInto(BenchmarkDataset $dataset, User $user, string $content, string $format): array
    {
        return DB::transaction(function () use ($dataset, $user, $content, $format): array {
            $dataset = $this->lock($dataset);
            $parsed = $this->importer->parse($content, $format, $this->existingExternalIds($dataset));

            $this->bumpVersion($dataset, 'cases_added', sprintf('Imported %d case(s).', count($parsed['cases'])), $user);
            $this->insertCases($dataset, $parsed['cases'], 'import', $user);

            return ['dataset' => $dataset, 'added' => count($parsed['cases'])];
        });
    }

    /**
     * @param  array<string, mixed>  $rawCase
     */
    public function addCase(BenchmarkDataset $dataset, User $user, array $rawCase): BenchmarkCase
    {
        return DB::transaction(function () use ($dataset, $user, $rawCase): BenchmarkCase {
            $dataset = $this->lock($dataset);
            [$case] = $this->importer->validateCases([$rawCase], $this->existingExternalIds($dataset), '');

            $this->bumpVersion($dataset, 'cases_added', sprintf('Added case "%s" manually.', $case['external_id']), $user);

            return $this->insertCases($dataset, [$case], 'manual', $user)[0];
        });
    }

    /**
     * Marks an existing reference as human-verified after an explicit reviewer action.
     * The expected text ensures only the text the reviewer actually saw gets verified.
     */
    public function verifyReference(BenchmarkCase $case, string $referenceId, string $expectedText, User $user): BenchmarkCase
    {
        return DB::transaction(function () use ($case, $referenceId, $expectedText, $user): BenchmarkCase {
            $dataset = $this->lock($case->dataset);
            $case->refresh();

            $references = $case->references;
            $index = $this->referenceIndex($references, $referenceId, $expectedText);

            if ($references[$index]['status'] === BenchmarkCase::REFERENCE_STATUS_HUMAN_VERIFIED) {
                return $case;
            }

            $this->bumpVersion($dataset, 'reference_verified', sprintf('Reference verified for case "%s".', $case->external_id), $user);

            $references[$index] = [
                ...$references[$index],
                'status' => BenchmarkCase::REFERENCE_STATUS_HUMAN_VERIFIED,
                'approved_by_user_id' => $user->public_id,
                'approved_by_name' => $user->name,
                'approved_at' => now()->toIso8601String(),
            ];

            $case->references = $references;
            $case->save();

            return $case;
        });
    }

    /**
     * Adds a manually entered alternative reference. It starts unverified; existing
     * references and their verification are left untouched.
     */
    public function addReference(BenchmarkCase $case, string $text, User $user): BenchmarkCase
    {
        return DB::transaction(function () use ($case, $text, $user): BenchmarkCase {
            $dataset = $this->lock($case->dataset);
            $case->refresh();

            $references = $case->references;
            $text = trim($text);

            if (count($references) >= self::MAX_REFERENCES) {
                throw ValidationException::withMessages([
                    'text' => sprintf('A case can have at most %d references.', self::MAX_REFERENCES),
                ]);
            }

            foreach ($references as $reference) {
                if (trim($reference['text']) === $text) {
                    throw ValidationException::withMessages(['text' => 'Another reference of this case already has this text.']);
                }
            }

            $added = [
                'id' => (string) Str::uuid(),
                'text' => $text,
                'status' => BenchmarkCase::REFERENCE_STATUS_UNVERIFIED,
                'origin' => 'manual',
                'provenance' => $this->defaultProvenance('manual', $user),
                'added_in_version' => $dataset->version + 1,
                'approved_by_user_id' => null,
                'approved_by_name' => null,
                'approved_at' => null,
                'source_result_id' => null,
            ];

            $this->bumpVersion($dataset, 'reference_added', sprintf('Reference added to case "%s".', $case->external_id), $user, [
                'case_id' => $case->public_id,
                'external_id' => $case->external_id,
                'reference_id' => $added['id'],
                'before' => null,
                'after' => $added,
            ]);

            $case->references = [...$references, $added];
            $case->save();

            return $case;
        });
    }

    /**
     * Replaces a reference text after a manual correction. The edited reference keeps
     * its id but loses any verification, because the new text has not been verified.
     * Saving the unchanged text is a no-op.
     *
     * @return array{case: BenchmarkCase, changed: bool}
     */
    public function editReference(BenchmarkCase $case, string $referenceId, string $text, string $expectedText, User $user): array
    {
        return DB::transaction(function () use ($case, $referenceId, $text, $expectedText, $user): array {
            $dataset = $this->lock($case->dataset);
            $case->refresh();

            $references = $case->references;
            $index = $this->referenceIndex($references, $referenceId, $expectedText);
            $before = $references[$index];
            $text = trim($text);

            if ($text === trim($before['text'])) {
                return ['case' => $case, 'changed' => false];
            }

            foreach ($references as $otherIndex => $reference) {
                if ($otherIndex !== $index && trim($reference['text']) === $text) {
                    throw ValidationException::withMessages(['text' => 'Another reference of this case already has this text.']);
                }
            }

            $after = [
                ...$before,
                'text' => $text,
                'status' => BenchmarkCase::REFERENCE_STATUS_UNVERIFIED,
                'origin' => 'manual_edit',
                'provenance' => sprintf('Manually edited by %s in dataset version %d; awaiting human verification.', $user->name, $dataset->version + 1),
                'approved_by_user_id' => null,
                'approved_by_name' => null,
                'approved_at' => null,
                'source_result_id' => null,
            ];

            $this->bumpVersion($dataset, 'reference_edited', sprintf('Reference edited for case "%s".', $case->external_id), $user, [
                'case_id' => $case->public_id,
                'external_id' => $case->external_id,
                'reference_id' => $referenceId,
                'before' => $before,
                'after' => $after,
            ]);

            $references[$index] = $after;
            $case->references = $references;
            $case->save();

            return ['case' => $case, 'changed' => true];
        });
    }

    /**
     * Removes a wrong reference. The removed record stays in the changelog, and the
     * last reference of a case cannot be removed (edit it instead).
     */
    public function removeReference(BenchmarkCase $case, string $referenceId, string $expectedText, User $user): BenchmarkCase
    {
        return DB::transaction(function () use ($case, $referenceId, $expectedText, $user): BenchmarkCase {
            $dataset = $this->lock($case->dataset);
            $case->refresh();

            $references = $case->references;
            $index = $this->referenceIndex($references, $referenceId, $expectedText);

            if (count($references) <= 1) {
                throw ValidationException::withMessages([
                    'reference' => 'A case needs at least one reference. Edit this reference instead of removing it.',
                ]);
            }

            $removed = $references[$index];
            unset($references[$index]);

            $this->bumpVersion($dataset, 'reference_removed', sprintf('Reference removed from case "%s".', $case->external_id), $user, [
                'case_id' => $case->public_id,
                'external_id' => $case->external_id,
                'reference_id' => $referenceId,
                'before' => $removed,
                'after' => null,
            ]);

            $case->references = array_values($references);
            $case->save();

            return $case;
        });
    }

    /**
     * @param  list<array<string, mixed>>  $references
     */
    private function referenceIndex(array $references, string $referenceId, string $expectedText): int
    {
        $index = array_search($referenceId, array_column($references, 'id'), true);

        if (! is_int($index)) {
            abort(404, 'Reference not found for this case.');
        }

        if (trim((string) $references[$index]['text']) !== trim($expectedText)) {
            throw ValidationException::withMessages([
                'expected_text' => 'This reference was changed by someone else. Reload the case and try again.',
            ]);
        }

        return $index;
    }

    /**
     * Adds a human-approved alternative translation to the live case. Must be
     * called inside the review transaction; historical run snapshots are untouched.
     *
     * @return array{reference_id: string, text: string, dataset_version: int}
     */
    public function approveAlternative(BenchmarkCase $case, string $text, User $user, BenchmarkResult $result): array
    {
        $dataset = $this->lock($case->dataset);
        $case->refresh();

        $text = trim($text);

        if ($text === '') {
            throw ValidationException::withMessages(['reference_text' => 'Reference text cannot be empty.']);
        }

        if (mb_strlen($text) > self::MAX_REFERENCE_LENGTH) {
            throw ValidationException::withMessages([
                'reference_text' => sprintf('The approved reference may not be longer than %d characters. Shorten it in the reference text field before approving.', self::MAX_REFERENCE_LENGTH),
            ]);
        }

        $references = $case->references;
        $index = array_search($text, array_map(static fn (array $reference): string => trim($reference['text']), $references), true);

        if ($index !== false && $references[$index]['status'] === BenchmarkCase::REFERENCE_STATUS_HUMAN_VERIFIED) {
            return ['reference_id' => $references[$index]['id'], 'text' => $text, 'dataset_version' => $dataset->version];
        }

        if ($index === false && count($references) >= self::MAX_REFERENCES) {
            throw ValidationException::withMessages([
                'reference_text' => sprintf('This case already has %d references. Edit or remove one in the dataset before approving another.', self::MAX_REFERENCES),
            ]);
        }

        $this->bumpVersion($dataset, 'reference_approved', sprintf('Reference approved from review for case "%s".', $case->external_id), $user);

        $approval = [
            'status' => BenchmarkCase::REFERENCE_STATUS_HUMAN_VERIFIED,
            'approved_by_user_id' => $user->public_id,
            'approved_by_name' => $user->name,
            'approved_at' => now()->toIso8601String(),
            'source_result_id' => $result->public_id,
        ];

        if ($index !== false) {
            $references[$index] = [...$references[$index], ...$approval];
            $referenceId = $references[$index]['id'];
        } else {
            $referenceId = (string) Str::uuid();
            $references[] = [
                'id' => $referenceId,
                'text' => $text,
                'origin' => 'review_approved',
                'provenance' => sprintf('Approved during review of run %s.', $result->run->public_id),
                'added_in_version' => $dataset->version,
                ...$approval,
            ];
        }

        $case->references = $references;
        $case->save();

        return ['reference_id' => $referenceId, 'text' => $text, 'dataset_version' => $dataset->version];
    }

    /**
     * @param  list<NormalizedCase>  $cases
     * @return list<BenchmarkCase>
     */
    private function insertCases(BenchmarkDataset $dataset, array $cases, string $origin, User $user): array
    {
        $created = [];

        foreach ($cases as $case) {
            $created[] = $dataset->cases()->create([
                'external_id' => $case['external_id'],
                'source_language' => $case['source_language'],
                'target_language' => $case['target_language'],
                'formality' => $case['formality'],
                'domain' => $case['domain'],
                'split' => $case['split'],
                'source_text' => $case['source_text'],
                'instructions' => $case['instructions'],
                'context' => $case['context'],
                'code_context' => $case['code_context'],
                'metadata' => $case['metadata'],
                'added_in_version' => $dataset->version,
                'references' => array_map(fn (array $reference): array => [
                    'id' => (string) Str::uuid(),
                    'text' => $reference['text'],
                    'status' => $reference['status'],
                    'origin' => $origin,
                    'provenance' => $reference['provenance'] ?? $this->defaultProvenance($origin, $user),
                    'added_in_version' => $dataset->version,
                    'approved_by_user_id' => null,
                    'approved_by_name' => null,
                    'approved_at' => null,
                    'source_result_id' => null,
                ], $case['references']),
            ]);
        }

        return $created;
    }

    private function defaultProvenance(string $origin, User $user): string
    {
        return match ($origin) {
            'manual' => sprintf('Entered manually by %s.', $user->name),
            default => sprintf('Imported by %s.', $user->name),
        };
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function bumpVersion(BenchmarkDataset $dataset, string $change, string $summary, User $user, array $details = []): void
    {
        $dataset->version++;
        $dataset->changelog = [...$dataset->changelog, $this->changelogEntry($dataset->version, $change, $summary, $user, $details)];
        $dataset->save();
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array{version: int, change: string, summary: string, user_id: string|null, user_name: string|null, at: string, details?: array<string, mixed>}
     */
    private function changelogEntry(int $version, string $change, string $summary, User $user, array $details = []): array
    {
        $entry = [
            'version' => $version,
            'change' => $change,
            'summary' => $summary,
            'user_id' => $user->public_id,
            'user_name' => $user->name,
            'at' => now()->toIso8601String(),
        ];

        if ($details !== []) {
            $entry['details'] = $details;
        }

        return $entry;
    }

    private function lock(BenchmarkDataset $dataset): BenchmarkDataset
    {
        return BenchmarkDataset::query()->whereKey($dataset->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @return list<string>
     */
    private function existingExternalIds(BenchmarkDataset $dataset): array
    {
        return array_values(array_map(
            static fn (mixed $id): string => (string) $id,
            $dataset->cases()->pluck('external_id')->all(),
        ));
    }
}
