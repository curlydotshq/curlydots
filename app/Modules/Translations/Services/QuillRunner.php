<?php

namespace App\Modules\Translations\Services;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class QuillRunner
{
    public const TIMEOUT_SECONDS = 35;

    /**
     * @param  list<string>  $texts
     * @return list<list<array{string, string}>|null> Null marks an isolated inference failure.
     */
    public function run(string $language, array $texts): array
    {
        $python = base_path('nlp/target/quill/runtime/bin/python3');
        if (! function_exists('proc_open') || ! is_executable($python)) {
            return [];
        }

        $batch = [];
        $bytes = 0;
        foreach ($texts as $text) {
            if (count($batch) >= 3000 || ($bytes += strlen($text)) > 524288) {
                break;
            }
            $batch[] = $text;
        }
        if ($batch === []) {
            return [];
        }

        $env = array_fill_keys(array_keys(getenv() + $_SERVER + $_ENV), false);
        $env['OPENBLAS_NUM_THREADS'] = '1';
        $input = json_encode($batch, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $process = new Process([$python, '-IB', base_path('nlp/quill.py'), $language], base_path(), $env, $input, self::TIMEOUT_SECONDS);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            // Only complete newline-delimited records can be reused.
        } catch (ExceptionInterface) {
            return [];
        }

        if (! $process->isSuccessful()) {
            Log::warning('Quill process stopped before finishing.', ['exit_code' => $process->getExitCode()]);
        }
        if (str_contains($process->getErrorOutput(), 'Quill skipped one invalid message')) {
            Log::warning('Quill skipped invalid input.');
        }
        $lines = explode("\n", $process->getOutput());
        array_pop($lines);
        if (count($lines) > count($batch)) {
            return [];
        }
        $rows = [];
        foreach ($lines as $line) {
            if ($line === 'null') {
                $rows[] = null;

                continue;
            }
            $terms = json_decode($line, true, 4);
            if (! is_array($terms) || ! array_is_list($terms)) {
                return [];
            }
            foreach ($terms as $pair) {
                if (! is_array($pair) || ! array_is_list($pair) || count($pair) !== 2) {
                    return [];
                }
                foreach ($pair as $value) {
                    if (! is_string($value) || ! preg_match('/^\p{L}[\p{L}\p{M}]*(?: \p{L}[\p{L}\p{M}]*)?$/uD', $value)) {
                        return [];
                    }
                }
            }
            $rows[] = $terms;
        }

        return $rows;
    }
}
