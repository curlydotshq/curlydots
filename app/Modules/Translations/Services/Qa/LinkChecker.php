<?php

namespace App\Modules\Translations\Services\Qa;

use App\Modules\Translations\Data\TranslationQaIssue;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Enums\TranslationQaConfidence;
use App\Modules\Translations\Enums\TranslationQaSeverity;

/**
 * Compares web and email addresses. An address that only names another language
 * ("/en/help" and "/de/help") and invented sample addresses may differ.
 */
class LinkChecker
{
    /** Ends at spaces, quotes, plural separators and scripts written without spaces. */
    private const URL = '~(?:https?://|\bwww\.)[^\s<>"`|\\\\\x{1F}\x{3000}-\x{30FF}\x{4E00}-\x{9FFF}\x{AC00}-\x{D7AF}\x{FF00}-\x{FFEF}]+~iu';

    private const EMAIL = '~(?<![\w.+-])[\w.+-]+@[\w-]+(?:\.[\w-]+)+~u';

    /**
     * @return list<TranslationQaIssue>
     */
    public function check(string $source, string $target): array
    {
        return [
            ...$this->compare($this->urls($source), $this->urls($target)),
            ...$this->compare($this->emails($source), $this->emails($target)),
        ];
    }

    public function withoutLinks(string $text): string
    {
        return (string) preg_replace([self::URL, self::EMAIL], ' ', $text);
    }

    /**
     * @param  array<string, string>  $expected  addresses by their comparable form
     * @param  array<string, string>  $actual
     * @return list<TranslationQaIssue>
     */
    private function compare(array $expected, array $actual): array
    {
        $missing = array_values(array_diff_key($expected, $actual));
        $unexpected = array_values(array_diff_key($actual, $expected));

        if ($missing === [] && $unexpected === []) {
            return [];
        }

        if (count($missing) === 1 && count($unexpected) === 1) {
            return [$this->issue($missing[0], $unexpected[0])];
        }

        return [
            ...array_map(fn (string $address): TranslationQaIssue => $this->issue($address, null), $missing),
            ...array_map(fn (string $address): TranslationQaIssue => $this->issue(null, $address), $unexpected),
        ];
    }

    private function issue(?string $expected, ?string $actual): TranslationQaIssue
    {
        return new TranslationQaIssue(TranslationQaCheck::ChangedLink, TranslationQaSeverity::Error, TranslationQaConfidence::High, true, $expected, $actual);
    }

    /**
     * @return array<string, string>
     */
    private function urls(string $text): array
    {
        preg_match_all(self::URL, $text, $matches);
        $urls = [];

        foreach ($matches[0] as $url) {
            $url = $this->trimPunctuation($url);

            if (! $this->isSample((string) parse_url(str_starts_with(strtolower($url), 'www.') ? "http://{$url}" : $url, PHP_URL_HOST))) {
                $urls[$this->withoutLanguage($url)] = $url;
            }
        }

        return $urls;
    }

    /**
     * @return array<string, string>
     */
    private function emails(string $text): array
    {
        preg_match_all(self::EMAIL, (string) preg_replace(self::URL, ' ', $text), $matches);
        $emails = [];

        foreach ($matches[0] as $email) {
            [$name, $host] = explode('@', $email, 2);

            if (! $this->isSample($host) && preg_match('/^(?:you|your[._-]?\w*|name|email|user(?:name)?|john|jane|(?:john|jane)[._-]?doe)$/i', $name) !== 1) {
                $emails[mb_strtolower($email)] = $email;
            }
        }

        return $emails;
    }

    private function isSample(string $host): bool
    {
        return preg_match('/(?:^|\.)(?:example|test|invalid|localhost|beispiel|ejemplo|exemple|esempio|exemplo|voorbeeld|yourdomain|domain|company|acme)(?:\.[a-z.]+)?$/i', $host) === 1;
    }

    private function trimPunctuation(string $url): string
    {
        do {
            $before = $url;
            $url = (string) preg_replace('/[.,;:!?*_\'’”»…\]]+$/u', '', $url);

            foreach (['(' => ')', '{' => '}'] as $open => $close) {
                if (str_ends_with($url, $close) && substr_count($url, $close) > substr_count($url, $open)) {
                    $url = substr($url, 0, -1);
                }
            }
        } while ($url !== $before);

        return $url;
    }

    private function withoutLanguage(string $url): string
    {
        $language = '[a-z]{2}(?:[-_][a-z]{2,4})?';

        return rtrim((string) preg_replace(
            ["~^(https?://)?(?:www\.|{$language}\.)?~i", "~/{$language}(?=/|$|[?#])~i", "~([?&](?:lang|language|locale|hl)=){$language}\b~i"],
            ['', '', '$1'],
            $url,
        ), '/');
    }
}
