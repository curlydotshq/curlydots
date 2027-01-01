<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;

final class QuillTermExtractor
{
    /** With a full run of 35 seconds this still fits the 90 seconds of WarmQuillTermsJob. */
    private const LOCK_WAIT_SECONDS = 30;

    public function __construct(private LocalTermExtractor $local, private QuillRunner $runner) {}

    /**
     * Cache both the lemma and the observed spelling. Existing glossary decisions
     * for inflected words must still apply after switching to Quill.
     *
     * @param  array<array-key, string>  $texts
     * @param  array<string, string>  $aliases
     * @return array<array-key, list<string>>|null Null prevents spending on incomplete analysis.
     */
    public function extract(Project $project, array $texts, string $tag, array &$aliases = [], bool $cacheOnly = false, bool &$more = false): ?array
    {
        $aliases = [];
        $more = false;
        $language = strtolower(explode('-', $tag)[0]);
        $key = sprintf('quill:v3:local%d:%d:%s', LocalTermExtractor::VERSION, $project->id, $language);
        $hashes = array_map('sha1', $texts);
        /** @var array<string, list<array{string, string}>> $known */
        $known = array_intersect_key(Cache::get($key, []), array_flip($hashes));
        $missing = array_diff_key(array_combine($hashes, $texts), $known);

        if (! $cacheOnly && $missing !== []) {
            $lock = $this->lock();
            if ($lock === null) {
                $more = true;

                return null;
            }

            try {
                // The run this one waited for may have analysed the same texts for another target language.
                /** @var array<string, list<array{string, string}>> $known */
                $known = array_intersect_key(Cache::get($key, []), array_flip($hashes));
                $missing = array_diff_key($missing, $known);
                $visible = array_map(fn (string $text): string => trim($this->local->visibleText($text)), $missing);
                $unique = array_values(array_unique(array_diff($visible, ['', '|'])));
                $rows = $unique === [] ? [] : $this->runner->run($language, $unique);
                $byText = array_combine(array_slice($unique, 0, count($rows)), $rows);
                $byText[''] = $byText['|'] = [];
                foreach ($visible as $hash => $text) {
                    if (isset($byText[$text])) {
                        $known[$hash] = $byText[$text];
                    }
                }

                // A later job can resume a large catalog within the 45 second preparation budget.
                Cache::lock($key.':merge', 10)->block(2, static function () use ($key, $known): void {
                    Cache::put($key, $known + Cache::get($key, []), now()->addDays(30));
                });
                if (count($rows) !== count($unique) || in_array(null, $rows, true)) {
                    if (count($rows) < count($unique) && count(array_filter($rows, 'is_array')) > 0) {
                        $more = true;

                        return null;
                    }
                    Log::warning('Quill analysis incomplete. Skipping glossary generation.', ['project_id' => $project->id]);

                    return null;
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        $result = [];
        $forms = [];
        foreach ($hashes as $index => $hash) {
            $terms = [];
            foreach ($known[$hash] ?? [] as [$term, $form]) {
                $terms[$term] = $term;
                $forms[$form][$term] = true;
            }
            $result[$index] = array_values($terms);
        }
        foreach ($forms as $form => $lemmas) {
            if (count($lemmas) === 1 && ! isset($lemmas[$form])) {
                $aliases[$form] = array_key_first($lemmas);
            }
        }

        return $result;
    }

    /**
     * One run needs about 365 MB, so only one may run on a server at a time. The
     * operating system frees a file lock when its process dies.
     *
     * @return resource|null Null when other runs kept the lock for the whole wait.
     */
    private function lock(): mixed
    {
        $file = fopen(storage_path('framework/quill.lock'), 'c');
        if ($file === false) {
            throw new RuntimeException('The Quill lock file could not be opened.');
        }

        for ($waited = 0; ! flock($file, LOCK_EX | LOCK_NB); $waited++) {
            if ($waited >= self::LOCK_WAIT_SECONDS) {
                fclose($file);

                return null;
            }
            Sleep::for(1)->second();
        }

        return $file;
    }
}
