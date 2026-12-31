<?php

namespace App\Modules\Translations\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidCodeContext implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->isValidCodeContext($value)) {
            $fail('Code context must be a string or an array of strings or objects.');
        }
    }

    private function isValidCodeContext(mixed $value): bool
    {
        if ($value === null || is_string($value)) {
            return true;
        }

        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (! $this->isValidContextItem($item)) {
                return false;
            }
        }

        return true;
    }

    private function isValidContextItem(mixed $item): bool
    {
        if (is_string($item)) {
            return true;
        }

        if (! is_array($item) || array_is_list($item)) {
            return false;
        }

        if (array_key_exists('filePath', $item) && ! is_string($item['filePath']) && $item['filePath'] !== null) {
            return false;
        }

        if (array_key_exists('lineNumber', $item) && ! is_int($item['lineNumber']) && $item['lineNumber'] !== null) {
            return false;
        }

        if (array_key_exists('snippet', $item) && ! is_string($item['snippet']) && $item['snippet'] !== null) {
            return false;
        }

        return $this->hasMeaningfulSupportedValue($item);
    }

    /**
     * @param array{filePath?: string|null, lineNumber?: int|null, snippet?: string|null} $item
     */
    private function hasMeaningfulSupportedValue(array $item): bool
    {
        $filePath = $item['filePath'] ?? null;
        if (is_string($filePath) && trim($filePath) !== '') {
            return true;
        }

        $lineNumber = $item['lineNumber'] ?? null;
        if (is_int($lineNumber) && $lineNumber > 0) {
            return true;
        }

        $snippet = $item['snippet'] ?? null;

        return is_string($snippet) && trim($snippet) !== '';
    }
}
