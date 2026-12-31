<?php

namespace App\Modules\Translations\Services\Qa;

use App\Modules\Translations\Data\TranslationQaIssue;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Enums\TranslationQaConfidence;
use App\Modules\Translations\Enums\TranslationQaSeverity;

/**
 * Compares HTML, component tags such as "<Link>" and numbered tags such as "<0>". A name
 * in angle brackets that is no known element and is never closed, such as "<your name>",
 * is ordinary text that may be translated.
 *
 * @phpstan-type Tag array{name: string, kind: string, attributes: array<string, string>}
 */
class MarkupChecker
{
    private const TAG = '~<(/?)([A-Za-z][\w:.-]*|\d+)((?:\s+(?:[^<>"\']|"[^"]*"|\'[^\']*\')*)?)(/?)>~u';

    private const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    private const ELEMENTS = [
        'a', 'abbr', 'address', 'article', 'aside', 'b', 'bdi', 'bdo', 'big', 'blockquote', 'button', 'caption', 'center', 'cite', 'code',
        'dd', 'del', 'details', 'dfn', 'div', 'dl', 'dt', 'em', 'figcaption', 'figure', 'font', 'footer', 'form', 'h1', 'h2', 'h3', 'h4',
        'h5', 'h6', 'header', 'i', 'iframe', 'ins', 'kbd', 'label', 'li', 'main', 'mark', 'nav', 'ol', 'option', 'p', 'path', 'picture',
        'pre', 'q', 's', 'samp', 'script', 'section', 'select', 'small', 'span', 'strike', 'strong', 'style', 'sub', 'summary', 'sup',
        'svg', 'table', 'tbody', 'td', 'template', 'textarea', 'tfoot', 'th', 'thead', 'time', 'tr', 'tt', 'u', 'ul', 'var', 'video',
        ...self::VOID,
    ];

    private const TRANSLATABLE_ATTRIBUTES = ['title', 'alt', 'aria-label', 'aria-description', 'placeholder', 'label', 'lang', 'dir', 'hreflang'];

    /** LinkChecker compares absolute addresses. */
    private const LINK_ATTRIBUTES = ['href', 'src', 'to'];

    /**
     * @param  bool  $perVariant  The texts hold plural variants, whose number depends on the language, so only the kinds of tags are compared.
     * @return list<TranslationQaIssue>
     */
    public function check(string $source, string $target, bool $perVariant): array
    {
        $sourceTags = $this->tags($source, []);
        $targetTags = $this->tags($target, array_column($sourceTags, 'name'));

        if ($sourceTags === [] && $targetTags === []) {
            return [];
        }

        $expected = $this->counts($sourceTags, $perVariant);
        $actual = $this->counts($targetTags, $perVariant);
        $missing = $this->difference($expected, $actual);
        $unexpected = $this->difference($actual, $expected);

        if ($missing !== [] || $unexpected !== []) {
            $onlyBreaks = array_diff([...$missing, ...$unexpected], ['<br>', '<wbr>']) === [];

            return [new TranslationQaIssue(
                TranslationQaCheck::BrokenMarkup,
                $onlyBreaks ? TranslationQaSeverity::Warning : TranslationQaSeverity::Error,
                $onlyBreaks || ! $this->isWellFormed($sourceTags) ? TranslationQaConfidence::Medium : TranslationQaConfidence::High,
                true,
                $missing === [] ? null : implode(' ', $missing),
                $unexpected === [] ? null : implode(' ', $unexpected),
            )];
        }

        if ($this->isWellFormed($sourceTags) && ! $this->isWellFormed($targetTags)) {
            return [new TranslationQaIssue(
                TranslationQaCheck::BrokenMarkup,
                TranslationQaSeverity::Error,
                TranslationQaConfidence::High,
                true,
                implode('', array_map($this->label(...), $sourceTags)),
                implode('', array_map($this->label(...), $targetTags)),
            )];
        }

        return $this->attributeIssues($sourceTags, $targetTags, $perVariant);
    }

    public function withoutTags(string $text): string
    {
        return (string) preg_replace(self::TAG, ' ', $text);
    }

    /**
     * @param  list<string>  $knownNames
     * @return list<Tag>
     */
    private function tags(string $text, array $knownNames): array
    {
        preg_match_all(self::TAG, $text, $matches, PREG_SET_ORDER);
        $closed = [];

        foreach ($matches as $match) {
            if ($match[1] === '/') {
                $closed[$match[2]] = true;
            }
        }

        $tags = [];

        foreach ($matches as [, $slash, $name, $rest, $selfClosing]) {
            // "<Link>" is a component, "<link>" and "<LINK>" are the element.
            $isElement = in_array(strtolower($name), self::ELEMENTS, true) && in_array($name, [strtolower($name), strtoupper($name)], true);

            if (! $isElement && ! ctype_digit($name) && $selfClosing === '' && ! isset($closed[$name]) && ! in_array($name, $knownNames, true)) {
                continue;
            }

            $name = $isElement ? strtolower($name) : $name;
            $tags[] = [
                'name' => $name,
                'kind' => match (true) {
                    in_array($name, self::VOID, true), $selfClosing !== '' => 'void',
                    $slash !== '' => 'close',
                    default => 'open',
                },
                'attributes' => $this->attributes($rest),
            ];
        }

        return $tags;
    }

    /**
     * @return array<string, string>
     */
    private function attributes(string $text): array
    {
        preg_match_all('/([^\s=\/"\'<>]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'<>]+))?/u', $text, $matches, PREG_SET_ORDER);
        $attributes = [];

        foreach ($matches as $match) {
            $attributes[strtolower($match[1])] = trim($match[2] ?? '', '"\' ');
        }

        ksort($attributes);

        return array_diff_key($attributes, array_flip(self::TRANSLATABLE_ATTRIBUTES));
    }

    /**
     * @param  Tag  $tag
     */
    private function label(array $tag): string
    {
        return match ($tag['kind']) {
            'close' => "</{$tag['name']}>",
            'void' => in_array($tag['name'], self::VOID, true) ? "<{$tag['name']}>" : "<{$tag['name']}/>",
            default => "<{$tag['name']}>",
        };
    }

    /**
     * @param  list<Tag>  $tags
     * @return array<string, int>
     */
    private function counts(array $tags, bool $perVariant): array
    {
        $counts = array_count_values(array_map($this->label(...), $tags));

        return $perVariant ? array_map(static fn (): int => 1, $counts) : $counts;
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<string, int>  $others
     * @return list<string>
     */
    private function difference(array $counts, array $others): array
    {
        $labels = [];

        foreach ($counts as $label => $count) {
            array_push($labels, ...array_fill(0, max(0, $count - ($others[$label] ?? 0)), (string) $label));
        }

        return $labels;
    }

    /**
     * @param  list<Tag>  $tags
     */
    private function isWellFormed(array $tags): bool
    {
        $open = [];

        foreach ($tags as $tag) {
            if ($tag['kind'] === 'open') {
                $open[] = $tag['name'];
            } elseif ($tag['kind'] === 'close' && array_pop($open) !== $tag['name']) {
                return false;
            }
        }

        return $open === [];
    }

    /**
     * The tags match by now, but may stand in another order, so attributes are compared
     * over all tags of one name.
     *
     * @param  list<Tag>  $sourceTags
     * @param  list<Tag>  $targetTags
     * @return list<TranslationQaIssue>
     */
    private function attributeIssues(array $sourceTags, array $targetTags, bool $perVariant): array
    {
        $expected = $this->attributeLabels($sourceTags, $perVariant);
        $actual = $this->attributeLabels($targetTags, $perVariant);
        $missing = array_keys(array_diff_key($expected, $actual));
        $unexpected = array_keys(array_diff_key($actual, $expected));

        if ($missing === [] && $unexpected === []) {
            return [];
        }

        // A relative address may lead to the same page in the other language.
        $onlyAddresses = array_filter([...array_diff_key($expected, $actual), ...array_diff_key($actual, $expected)], static fn (bool $isAddress): bool => ! $isAddress) === []
            && count($missing) === count($unexpected);

        return [new TranslationQaIssue(
            $onlyAddresses ? TranslationQaCheck::ChangedLink : TranslationQaCheck::BrokenMarkup,
            $onlyAddresses ? TranslationQaSeverity::Warning : TranslationQaSeverity::Error,
            $onlyAddresses ? TranslationQaConfidence::Medium : TranslationQaConfidence::High,
            true,
            $missing === [] ? null : implode(' ', $missing),
            $unexpected === [] ? null : implode(' ', $unexpected),
        )];
    }

    /**
     * @param  list<Tag>  $tags
     * @return array<string, bool> whether each attribute holds a relative address, by its text; repeated ones are numbered
     */
    private function attributeLabels(array $tags, bool $perVariant): array
    {
        $labels = [];
        $seen = [];

        foreach ($tags as $tag) {
            foreach ($tag['attributes'] as $attribute => $value) {
                $isLink = in_array($attribute, self::LINK_ATTRIBUTES, true);
                $isAbsolute = $isLink && preg_match('~^(?:https?:|www\.|mailto:)~i', $value) === 1;
                $label = "<{$tag['name']} {$attribute}".($value === '' || $isAbsolute ? '' : "=\"{$value}\"").'>';
                $seen[$label] = ($seen[$label] ?? 0) + 1;

                if (! $perVariant || $seen[$label] === 1) {
                    $labels[$seen[$label] === 1 ? $label : "{$label} ({$seen[$label]})"] = $isLink && ! $isAbsolute && $value !== '';
                }
            }
        }

        return $labels;
    }
}
