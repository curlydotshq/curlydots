<?php

namespace App\Modules\Benchmarks\Services;

use App\Modules\Benchmarks\Models\BenchmarkCase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;

/**
 * Parses and validates an entire JSON or JSONL import before anything is written.
 * Any invalid case rejects the whole import.
 *
 * @phpstan-type NormalizedCase array{
 *     external_id: string,
 *     source_language: string,
 *     target_language: string,
 *     formality: string|null,
 *     domain: string,
 *     split: string,
 *     source_text: string,
 *     instructions: string|null,
 *     context: string|null,
 *     code_context: string|null,
 *     references: list<array{text: string, status: string, provenance: string|null}>,
 *     metadata: array<string, scalar|null>|null
 * }
 */
class BenchmarkDatasetImporter
{
    public const FORMATS = ['json', 'jsonl'];

    private const MAX_REPORTED_ERRORS = 100;

    private const MAX_TEXT_LENGTH = 10000;

    private const DATASET_META_KEYS = ['name', 'description', 'source_url', 'license', 'provenance'];

    /**
     * @return array<string, list<mixed>>
     */
    public static function caseRules(): array
    {
        return [
            'id' => ['required', 'string', 'max:191', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:\/-]*$/'],
            'source_language' => ['required', 'string', Rule::in(['en', 'de'])],
            'target_language' => ['required', 'string', Rule::in(['en', 'de']), 'different:source_language'],
            'source' => ['required', 'string', 'max:10000'],
            'references' => ['required', 'array', 'min:1', 'max:10'],
            'references.*' => ['required'],
            'references.*.text' => ['sometimes', 'required', 'string', 'max:10000'],
            'references.*.status' => ['sometimes', 'nullable', Rule::in([BenchmarkCase::REFERENCE_STATUS_UNVERIFIED, BenchmarkCase::REFERENCE_STATUS_HUMAN_VERIFIED])],
            'references.*.provenance' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'domain' => ['nullable', 'string', 'max:64'],
            'split' => ['nullable', 'string', Rule::in(['dev', 'test'])],
            'formality' => ['nullable', 'string', Rule::in(['formal', 'informal'])],
            'instructions' => ['nullable', 'string', 'max:4000'],
            'context' => ['nullable', 'string', 'max:4000'],
            'code_context' => ['nullable', 'string', 'max:8000'],
            'metadata' => ['nullable', 'array', 'max:20'],
        ];
    }

    /**
     * Rules for dataset metadata, applied after file metadata and form fields are merged.
     *
     * @return array<string, list<string>>
     */
    public static function datasetMetadataRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'source_url' => ['nullable', 'string', 'url:http,https', 'max:2048'],
            'license' => ['nullable', 'string', 'max:191'],
            'provenance' => ['nullable', 'string', 'max:4000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{name: string, description?: string|null, source_url?: string|null, license?: string|null, provenance?: string|null}
     */
    public function validateDatasetMetadata(array $metadata): array
    {
        $validator = Validator::make($metadata, self::datasetMetadataRules(), [
            'name.required' => 'A dataset name is required (form field or "dataset.name" in the file).',
        ]);

        /** @var array{name: string, description?: string|null, source_url?: string|null, license?: string|null, provenance?: string|null} $validated */
        $validated = $validator->validate();

        return $validated;
    }

    public static function inferFormat(?string $explicitFormat, ?string $fileName): ?string
    {
        if ($explicitFormat !== null && $explicitFormat !== '') {
            return in_array($explicitFormat, self::FORMATS, true) ? $explicitFormat : null;
        }

        if ($fileName === null) {
            return null;
        }

        return match (mb_strtolower(pathinfo($fileName, PATHINFO_EXTENSION))) {
            'json' => 'json',
            'jsonl', 'ndjson' => 'jsonl',
            default => null,
        };
    }

    /**
     * @param  list<string>  $existingExternalIds
     * @return array{dataset: array<string, mixed>, cases: list<NormalizedCase>}
     */
    public function parse(string $content, string $format, array $existingExternalIds = []): array
    {
        if (strlen($content) > (int) config('benchmarks.import_max_bytes')) {
            throw ValidationException::withMessages([
                'content' => sprintf('Import payload exceeds the %d KB limit.', intdiv((int) config('benchmarks.import_max_bytes'), 1024)),
            ]);
        }

        if (trim($content) === '') {
            throw ValidationException::withMessages(['content' => 'Import payload is empty.']);
        }

        [$datasetMeta, $rawCases] = match ($format) {
            'json' => $this->decodeJson($content),
            'jsonl' => [[], $this->decodeJsonLines($content)],
            default => throw ValidationException::withMessages(['format' => 'Unknown import format. Use json or jsonl.']),
        };

        if ($rawCases === []) {
            throw ValidationException::withMessages(['content' => 'Import contains no cases.']);
        }

        if (count($rawCases) > (int) config('benchmarks.import_max_cases')) {
            throw ValidationException::withMessages([
                'content' => sprintf('Import contains more than %d cases.', (int) config('benchmarks.import_max_cases')),
            ]);
        }

        return [
            'dataset' => $datasetMeta,
            'cases' => $this->validateCases($rawCases, $existingExternalIds),
        ];
    }

    /**
     * Case ids are compared case-insensitively (ids are ASCII-only), matching the
     * case-insensitive unique index on production databases, while the original
     * spelling is stored unchanged.
     *
     * @param  list<mixed>  $rawCases
     * @param  list<string>  $existingExternalIds
     * @return list<NormalizedCase>
     */
    public function validateCases(array $rawCases, array $existingExternalIds = [], string $errorPrefix = 'cases'): array
    {
        $errors = [];
        $normalized = [];

        /** @var array<string, array{source: string, id: string}> $seenIds */
        $seenIds = [];
        foreach ($existingExternalIds as $existingExternalId) {
            $seenIds[self::foldExternalId($existingExternalId)] = ['source' => 'existing', 'id' => $existingExternalId];
        }

        foreach ($rawCases as $index => $rawCase) {
            $key = $errorPrefix === '' ? '' : "{$errorPrefix}.{$index}.";

            if (! is_array($rawCase) || array_is_list($rawCase)) {
                $errors["{$key}case"] = ['Each case must be a JSON object.'];

                continue;
            }

            $caseErrors = $this->caseErrors($rawCase);

            $externalId = is_string($rawCase['id'] ?? null) ? trim($rawCase['id']) : null;
            $foldedId = $externalId !== null && $externalId !== '' ? self::foldExternalId($externalId) : null;

            if ($foldedId !== null && isset($seenIds[$foldedId])) {
                $caseErrors['id'][] = $this->duplicateIdMessage($externalId, $seenIds[$foldedId]);
            }

            if ($foldedId !== null) {
                $seenIds[$foldedId] ??= ['source' => 'import', 'id' => (string) $externalId];
            }

            if ($caseErrors !== []) {
                foreach ($caseErrors as $field => $messages) {
                    $errors[$key.$field] = $messages;
                }

                continue;
            }

            $normalized[] = $this->normalizeCase($rawCase);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(array_slice($errors, 0, self::MAX_REPORTED_ERRORS, true));
        }

        return $normalized;
    }

    public static function foldExternalId(string $externalId): string
    {
        return strtolower($externalId);
    }

    /**
     * @param  array{source: string, id: string}  $previous
     */
    private function duplicateIdMessage(?string $externalId, array $previous): string
    {
        $sameSpelling = $previous['id'] === $externalId;

        if ($previous['source'] === 'existing') {
            return $sameSpelling
                ? "Case id \"{$externalId}\" already exists in this dataset. Imports never overwrite existing cases."
                : "Case id \"{$externalId}\" conflicts with existing case \"{$previous['id']}\" (ids are compared case-insensitively). Imports never overwrite existing cases.";
        }

        return $sameSpelling
            ? "Duplicate case id \"{$externalId}\" in this import."
            : "Case id \"{$externalId}\" duplicates \"{$previous['id']}\" in this import (ids are compared case-insensitively).";
    }

    /**
     * @param  array<string, mixed>  $rawCase
     * @return array<string, list<string>>
     */
    private function caseErrors(array $rawCase): array
    {
        foreach (['source_language', 'target_language'] as $languageField) {
            if (is_string($rawCase[$languageField] ?? null)) {
                $rawCase[$languageField] = mb_strtolower(trim($rawCase[$languageField]));
            }
        }

        $validator = Validator::make($rawCase, self::caseRules(), [
            'source_language.in' => 'Only en and de are supported as source language.',
            'target_language.in' => 'Only en and de are supported as target language.',
            'target_language.different' => 'Source and target language must differ.',
            'references.required' => 'At least one approved reference translation is required.',
            'references.min' => 'At least one approved reference translation is required.',
        ]);

        /** @var array<string, list<string>> $errors */
        $errors = $validator->errors()->toArray();

        foreach ((array) ($rawCase['references'] ?? []) as $referenceIndex => $reference) {
            $text = is_array($reference) ? ($reference['text'] ?? null) : $reference;
            if (! is_string($text) || trim($text) === '') {
                $errors["references.{$referenceIndex}"] = ['Reference must be a non-empty string or an object with non-empty "text".'];
            } elseif (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
                $errors["references.{$referenceIndex}"] = ['Reference may not be longer than '.self::MAX_TEXT_LENGTH.' characters.'];
            }
        }

        $metadata = $rawCase['metadata'] ?? null;
        if (is_array($metadata)) {
            foreach ($metadata as $metadataKey => $metadataValue) {
                $isValidValue = $metadataValue === null || is_bool($metadataValue) || is_int($metadataValue) || is_float($metadataValue)
                    || (is_string($metadataValue) && mb_strlen($metadataValue) <= 2048);

                if (! is_string($metadataKey) || mb_strlen($metadataKey) > 64 || ! $isValidValue) {
                    $errors['metadata'] = ['Metadata must be a flat object of short scalar values (e.g. document, source, license).'];
                    break;
                }
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $rawCase
     * @return NormalizedCase
     */
    private function normalizeCase(array $rawCase): array
    {
        $references = [];
        foreach ($rawCase['references'] as $reference) {
            $references[] = [
                'text' => trim(is_array($reference) ? (string) $reference['text'] : (string) $reference),
                'status' => is_array($reference) && ($reference['status'] ?? null) === BenchmarkCase::REFERENCE_STATUS_HUMAN_VERIFIED
                    ? BenchmarkCase::REFERENCE_STATUS_HUMAN_VERIFIED
                    : BenchmarkCase::REFERENCE_STATUS_UNVERIFIED,
                'provenance' => is_array($reference) && is_string($reference['provenance'] ?? null) ? $reference['provenance'] : null,
            ];
        }

        $metadata = null;
        $rawMetadata = $rawCase['metadata'] ?? null;

        if (is_array($rawMetadata)) {
            foreach ($rawMetadata as $metadataKey => $metadataValue) {
                if (is_string($metadataKey) && ($metadataValue === null || is_scalar($metadataValue))) {
                    $metadata ??= [];
                    $metadata[$metadataKey] = $metadataValue;
                }
            }
        }

        return [
            'external_id' => trim((string) $rawCase['id']),
            'source_language' => mb_strtolower(trim((string) $rawCase['source_language'])),
            'target_language' => mb_strtolower(trim((string) $rawCase['target_language'])),
            'formality' => $this->nullableString($rawCase['formality'] ?? null),
            'domain' => $this->nullableString($rawCase['domain'] ?? null) ?? 'general',
            'split' => $this->nullableString($rawCase['split'] ?? null) ?? 'test',
            'source_text' => (string) $rawCase['source'],
            'instructions' => $this->nullableString($rawCase['instructions'] ?? null),
            'context' => $this->nullableString($rawCase['context'] ?? null),
            'code_context' => $this->nullableString($rawCase['code_context'] ?? null),
            'references' => $references,
            'metadata' => $metadata,
        ];
    }

    /**
     * Dataset metadata keeps its raw types so validation can reject non-string values.
     *
     * @return array{0: array<string, mixed>, 1: list<mixed>}
     */
    private function decodeJson(string $content): array
    {
        try {
            $decoded = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw ValidationException::withMessages(['content' => 'Invalid JSON: '.$exception->getMessage()]);
        }

        if (is_array($decoded) && array_is_list($decoded)) {
            return [[], $decoded];
        }

        if (is_array($decoded) && isset($decoded['cases']) && is_array($decoded['cases']) && array_is_list($decoded['cases'])) {
            $meta = [];
            $rawMeta = $decoded['dataset'] ?? [];

            if (! is_array($rawMeta) || ($rawMeta !== [] && array_is_list($rawMeta))) {
                throw ValidationException::withMessages(['dataset' => 'The "dataset" entry must be an object.']);
            }

            foreach (self::DATASET_META_KEYS as $metaKey) {
                $value = $rawMeta[$metaKey] ?? null;

                if (is_string($value) && trim($value) === '') {
                    continue;
                }

                if ($value !== null) {
                    $meta[$metaKey] = is_string($value) ? trim($value) : $value;
                }
            }

            return [$meta, $decoded['cases']];
        }

        throw ValidationException::withMessages([
            'content' => 'JSON imports must be an array of cases or an object with a "cases" array.',
        ]);
    }

    /**
     * @return list<mixed>
     */
    private function decodeJsonLines(string $content): array
    {
        $cases = [];
        $errors = [];

        foreach (preg_split('/\r\n|\n|\r/', $content) ?: [] as $lineIndex => $line) {
            if (trim($line) === '') {
                continue;
            }

            try {
                $cases[] = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                $errors['content.line_'.($lineIndex + 1)] = ['Line '.($lineIndex + 1).' is not valid JSON: '.$exception->getMessage()];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(array_slice($errors, 0, self::MAX_REPORTED_ERRORS, true));
        }

        return $cases;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
