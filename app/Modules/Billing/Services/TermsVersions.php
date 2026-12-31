<?php

namespace App\Modules\Billing\Services;

use RuntimeException;

/**
 * Released revisions of the terms of use, one directory per version under
 * resources/legal/terms with {en,de}.json, copied from the legal pages by
 * billing:snapshot-terms and never edited afterwards. A contract records the
 * version and the SHA-256 of its language's file when the buyer confirms the
 * order, and every confirmation email attaches exactly that file's text.
 */
class TermsVersions
{
    /**
     * The version new orders accept (billing.terms_version).
     */
    public function current(): string
    {
        return (string) config('billing.terms_version');
    }

    public function path(string $version, string $locale): string
    {
        return resource_path("legal/terms/{$version}/{$locale}.json");
    }

    public function exists(string $version, string $locale): bool
    {
        return preg_match('/^[0-9a-z.-]+$/', $version) === 1 && is_file($this->path($version, $locale));
    }

    public function sha256(string $version, string $locale): string
    {
        if (! $this->exists($version, $locale)) {
            throw new RuntimeException("Terms version {$version} has no {$locale} text.");
        }

        return (string) hash_file('sha256', $this->path($version, $locale));
    }

    /**
     * The text of a version as accepted: refuses a file whose hash no longer
     * matches the one stored with the contract, so nobody is sent edited terms.
     *
     * @return array{version: string, source: string, terms: array{title: string, updatedAt: string, version?: string, intro: list<string>, sections: list<array{id?: string, heading: string, paragraphs?: list<string>, items?: list<string>}>}}
     */
    public function document(string $version, string $locale, string $expectedSha256): array
    {
        if ($this->sha256($version, $locale) !== $expectedSha256) {
            throw new RuntimeException("Terms version {$version} ({$locale}) changed after it was accepted.");
        }

        /** @var array{version: string, source: string, terms: array{title: string, updatedAt: string, version?: string, intro: list<string>, sections: list<array{id?: string, heading: string, paragraphs?: list<string>, items?: list<string>}>}} $document */
        $document = json_decode((string) file_get_contents($this->path($version, $locale)), true, flags: JSON_THROW_ON_ERROR);

        return $document;
    }
}
