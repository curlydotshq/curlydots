<?php

namespace App\Modules\Projects\Services;

use InvalidArgumentException;

class LanguageTokenService
{
    public const MAX_TOKEN_LENGTH = 191;

    private const FORMALITIES = [
        'formal',
        'informal',
    ];

    public function canonicalToken(string $languageTag, ?string $formality = null): string
    {
        $normalizedTag = $this->normalizeLanguageTag($languageTag);
        $normalizedFormality = $this->normalizeFormality($formality);

        $token = json_encode([
            'l' => $normalizedTag,
            'f' => $normalizedFormality,
        ], JSON_THROW_ON_ERROR);

        if (strlen($token) > self::MAX_TOKEN_LENGTH) {
            throw new InvalidArgumentException('Language token exceeds storage constraints.');
        }

        return $token;
    }

    public function normalizeTokenOrLanguage(string $raw, ?string $formalityOverride = null): string
    {
        $trimmed = trim($raw);

        if ($trimmed === '') {
            throw new InvalidArgumentException('Language value cannot be empty.');
        }

        $decoded = json_decode($trimmed, true);

        if (
            is_array($decoded)
            && array_key_exists('l', $decoded)
            && is_string($decoded['l'])
        ) {
            $formality = $formalityOverride;
            if ($formality === null) {
                $decodedFormality = $decoded['f'] ?? null;
                $formality = is_string($decodedFormality) ? $decodedFormality : null;
            }

            return $this->canonicalToken($decoded['l'], $formality);
        }

        return $this->canonicalToken($trimmed, $formalityOverride);
    }

    /**
     * @return array{l: string, f: ?string}
     */
    public function parseTokenOrLanguage(string $raw): array
    {
        $token = $this->normalizeTokenOrLanguage($raw);
        $decoded = json_decode($token, true, 512, JSON_THROW_ON_ERROR);

        if (
            ! is_array($decoded)
            || ! isset($decoded['l'])
            || ! is_string($decoded['l'])
        ) {
            throw new InvalidArgumentException('Invalid language token.');
        }

        $formality = $decoded['f'] ?? null;

        return [
            'l' => $decoded['l'],
            'f' => is_string($formality) ? $formality : null,
        ];
    }

    public function normalizeLanguageTag(string $rawTag): string
    {
        $tag = trim($rawTag);

        if ($tag === '') {
            throw new InvalidArgumentException('Language tag cannot be empty.');
        }

        if (preg_match('/^und-x-/i', $tag) === 1) {
            return 'und-x-'.substr($tag, 6);
        }

        return $this->applyLanguageTagCase(str_replace('_', '-', $tag));
    }

    public function customPrivateUseTag(string $raw): string
    {
        $trimmed = trim($raw);

        if ($trimmed === '') {
            return 'und-x-custom';
        }

        return 'und-x-'.$trimmed;
    }

    /**
     * @return list<string>
     */
    public function lookupCandidates(string $tokenOrLanguage): array
    {
        $parsed = $this->parseTokenOrLanguage($tokenOrLanguage);
        $formality = $parsed['f'];
        $languageCandidates = $this->lookupLanguageTags($parsed['l']);

        /** @var list<string> $tokens */
        $tokens = [];
        foreach ($languageCandidates as $candidateTag) {
            if ($formality !== null) {
                $tokens[] = $this->canonicalToken($candidateTag, $formality);
            }

            $tokens[] = $this->canonicalToken($candidateTag, null);
        }

        return array_values(array_unique($tokens));
    }

    /**
     * @return list<string>
     */
    public function lookupLanguageTags(string $tokenOrLanguage): array
    {
        $parsed = $this->parseTokenOrLanguage($tokenOrLanguage);
        $languageTag = $parsed['l'];
        $segments = explode('-', $languageTag);

        /** @var list<string> $languageCandidates */
        $languageCandidates = [];
        for ($index = count($segments); $index >= 1; $index--) {
            $languageCandidates[] = implode('-', array_slice($segments, 0, $index));
        }

        return array_values(array_unique($languageCandidates));
    }

    public function humanReadableLabel(string $tokenOrLanguage, ?string $fallback = null, bool $withFormality = true): string
    {
        $parsed = $this->parseTokenOrLanguage($tokenOrLanguage);
        $tag = $parsed['l'];
        $formality = $parsed['f'];

        $display = $this->humanReadableTag($tag, $fallback);

        if (! $withFormality || $formality === null) {
            return $display;
        }

        return sprintf('%s (%s)', $display, ucfirst($formality));
    }

    public function humanReadableTag(string $tag, ?string $fallback = null): string
    {
        $normalizedTag = $this->normalizeLanguageTag($tag);

        if (str_starts_with($normalizedTag, 'und-x-')) {
            $privateUseLabel = $this->humanReadablePrivateUseTag($normalizedTag);

            if ($privateUseLabel !== '') {
                return $privateUseLabel;
            }
        }

        $localeForDisplay = str_replace('-', '_', $normalizedTag);
        $display = \Locale::getDisplayName($localeForDisplay, 'en');

        if (trim($display) === '' || str_starts_with($display, 'Unknown language')) {
            return $fallback ?? $normalizedTag;
        }

        return $display;
    }

    public function bcp47Tag(string $tokenOrLanguage): string
    {
        return $this->parseTokenOrLanguage($tokenOrLanguage)['l'];
    }

    public function formality(string $tokenOrLanguage): ?string
    {
        return $this->parseTokenOrLanguage($tokenOrLanguage)['f'];
    }

    public function normalizeFormalityForStorage(?string $formality): ?string
    {
        return $this->normalizeFormality($formality);
    }

    public function formalityLabel(?string $formality): string
    {
        return $formality === null ? 'neutral' : $formality;
    }

    public function fromCustomInput(string $rawLanguage, ?string $formality = null): string
    {
        return $this->canonicalToken(
            $this->customPrivateUseTag($rawLanguage),
            $formality,
        );
    }

    private function normalizeFormality(?string $formality): ?string
    {
        if ($formality === null) {
            return null;
        }

        $trimmed = mb_strtolower(trim($formality));

        if ($trimmed === '' || $trimmed === 'neutral') {
            return null;
        }

        if (! in_array($trimmed, self::FORMALITIES, true)) {
            throw new InvalidArgumentException('Invalid formality value.');
        }

        return $trimmed;
    }

    private function humanReadablePrivateUseTag(string $tag): string
    {
        if (! str_starts_with($tag, 'und-x-')) {
            return '';
        }

        $suffix = substr($tag, strlen('und-x-'));

        return trim($suffix);
    }

    private function applyLanguageTagCase(string $tag): string
    {
        $segments = explode('-', $tag);

        $result = [];
        $privateMode = false;

        foreach ($segments as $index => $segment) {
            $lower = mb_strtolower($segment);

            if ($index === 0) {
                $result[] = $lower;
                continue;
            }

            if ($privateMode) {
                $result[] = $lower;
                continue;
            }

            if ($lower === 'x') {
                $privateMode = true;
                $result[] = 'x';
                continue;
            }

            $isScript = strlen($segment) === 4 && ctype_alpha($segment);
            $isRegion = (strlen($segment) === 2 && ctype_alpha($segment))
                || (strlen($segment) === 3 && ctype_digit($segment));
            $isExtensionSingleton = strlen($segment) === 1;

            if ($isScript) {
                $result[] = ucfirst($lower);
                continue;
            }

            if ($isRegion) {
                $result[] = strtoupper($lower);
                continue;
            }

            if ($isExtensionSingleton) {
                $result[] = $lower;
                continue;
            }

            $result[] = $lower;
        }

        return implode('-', $result);
    }
}
