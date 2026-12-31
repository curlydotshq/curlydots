<?php

namespace App\Console\Commands;

use App\Modules\Billing\Services\TermsVersions;
use Illuminate\Console\Command;

/**
 * Freezes a release of the terms from the website's locale files
 * ({en-US,de-DE}.json, key legal.terms) as a new version for order
 * confirmations. An existing version is never overwritten.
 */
class SnapshotTermsCommand extends Command
{
    protected $signature = 'billing:snapshot-terms
        {version : New version label, such as 2026-12-21}
        {--source= : Directory with en-US.json and de-DE.json}
        {--ref= : Where the files come from, such as a commit, recorded with the snapshot}';

    protected $description = 'Store a released revision of the terms (EN and DE) for contract confirmations';

    private const LOCALES = ['en' => 'en-US.json', 'de' => 'de-DE.json'];

    public function handle(TermsVersions $versions): int
    {
        $version = (string) $this->argument('version');

        if (preg_match('/^[0-9a-z.-]+$/', $version) !== 1) {
            $this->error('Use lowercase letters, digits, dots and dashes for the version.');

            return self::FAILURE;
        }

        if (blank($this->option('source'))) {
            $this->error('Set --source to the directory with en-US.json and de-DE.json.');

            return self::FAILURE;
        }

        $documents = [];
        foreach (self::LOCALES as $locale => $file) {
            if ($versions->exists($version, $locale)) {
                $this->error("Version {$version} already exists; released terms are never changed. Use a new version.");

                return self::FAILURE;
            }

            $source = (string) $this->option('source');
            $path = rtrim(str_starts_with($source, '/') ? $source : base_path($source), '/').'/'.$file;
            $terms = is_file($path) ? json_decode((string) file_get_contents($path), true)['legal']['terms'] ?? null : null;

            if (! is_array($terms) || ! is_array($terms['sections'] ?? null) || ! collect($terms['sections'])->contains(fn ($section): bool => ($section['id'] ?? null) === 'withdrawal')) {
                $this->error("{$path} has no terms with a withdrawal section (id \"withdrawal\").");

                return self::FAILURE;
            }

            $documents[$locale] = [
                'version' => $version,
                'source' => trim(((string) $this->option('ref')).' '.(string) $this->option('source').'/'.$file),
                'terms' => $terms,
            ];
        }

        foreach ($documents as $locale => $document) {
            $path = $versions->path($version, $locale);
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }
            file_put_contents($path, json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }

        $this->info("Stored terms version {$version}. Set BILLING_TERMS_VERSION={$version} to offer it to new orders.");

        return self::SUCCESS;
    }
}
