<?php

namespace App\Modules\Translations\Services;

/**
 * Minimal, empirically validated default guidance for target languages where
 * production translation models consistently miss a language-specific UI rule.
 * Every hint yields to explicit project or target-language Translation rules.
 */
final class LanguageDefaultGuidance
{
    /**
     * @var array<string, string>
     */
    private const BY_PRIMARY_LANGUAGE = [
        'ar' => 'In ICU plural strings, omit the # numeral in the one and two branches (e.g. one {ملف واحد} two {ملفان}) rather than writing # before a dual noun. In Laravel pipe plural strings (trans_choice), expand [2,*] into Arabic buckets ({2} ملفان, [3,10], [11,99], [100,*]) instead of keeping a single [2,*] branch.',
        'cs' => 'When a past-tense UI message has a user placeholder of unknown gender (e.g. "{user} saved…"), prefer gender-neutral phrasing (passive or nominalized) over parenthetical forms like uložil(a).',
        'fr' => 'Use narrow non-breaking spaces (U+202F) before ?, !, and ;, and non-breaking spaces (U+00A0) before : and inside French guillemets « … » rather than plain ASCII spaces.',
        'he' => 'In ICU and Laravel plural strings for nouns with a dedicated dual form (such as time units: יומיים, שעתיים, שבועיים, חודשיים, שנתיים), include the two / {2} dual branch without a digit (e.g. two {יומיים}).',
        'pl' => 'When a past-tense UI message has a user placeholder of unknown gender (e.g. "{user} saved…"), prefer gender-neutral phrasing (passive or nominalized) over parenthetical forms like zapisał(a).',
        'ro' => 'In Laravel pipe plural strings (trans_choice), split [2,*] into [2,19] (without "de") and [20,*] (with "de" before the noun, e.g. [2,19] :count fișiere|[20,*] :count de fișiere).',
        'ru' => 'When a past-tense UI message has a user placeholder of unknown gender (e.g. "{user} saved…"), prefer gender-neutral phrasing (passive or nominalized) over parenthetical forms like сохранил(а).',
        'sk' => 'When a past-tense UI message has a user placeholder of unknown gender (e.g. "{user} saved…"), prefer gender-neutral phrasing (passive or nominalized) over parenthetical forms like uložil(a).',
        'uk' => 'When a past-tense UI message has a user placeholder of unknown gender (e.g. "{user} saved…"), prefer gender-neutral phrasing (passive or nominalized) over parenthetical forms like зберіг(ла).',
    ];

    public static function forTag(string $bcp47Tag): ?string
    {
        $normalized = strtolower(str_replace('_', '-', trim($bcp47Tag)));

        if ($normalized === '') {
            return null;
        }

        $subtags = explode('-', $normalized);
        $primary = $subtags[0];

        if ($primary === 'iw') {
            $primary = 'he';
        }

        // Canadian French (fr-CA) omits spaces before ?, !, and ; unlike European French.
        if ($primary === 'fr' && in_array('ca', array_slice($subtags, 1), true)) {
            return null;
        }

        return self::BY_PRIMARY_LANGUAGE[$primary] ?? null;
    }
}
