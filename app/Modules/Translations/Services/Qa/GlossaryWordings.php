<?php

namespace App\Modules\Translations\Services\Qa;

/**
 * How a question describes a glossary term that has several agreed wordings. When the
 * translation already uses some of them ("used"), the question is whether the term has the
 * meaning of another one here.
 *
 * @phpstan-type GlossaryTerm array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}
 */
final class GlossaryWordings
{
    /**
     * @param  GlossaryTerm  $term
     */
    public static function isChoice(array $term): bool
    {
        return ($term['used'] ?? []) !== [];
    }

    /**
     * What the translation should use instead.
     *
     * @param  GlossaryTerm  $term
     */
    public static function expected(array $term): string
    {
        return implode(' / ', array_diff($term['translations'], $term['used'] ?? []));
    }

    /**
     * What the wordings mean, or an empty string when there is nothing to tell.
     *
     * @param  GlossaryTerm  $term
     */
    public static function meanings(array $term): string
    {
        $meanings = array_filter($term['meanings'] ?? [], static fn (?string $meaning): bool => $meaning !== null);

        if (count($term['translations']) < 2 || $meanings === []) {
            return $term['meaning'] === null ? '' : "**Meaning of \"{$term['term']}\":** {$term['meaning']}\n\n";
        }

        $lines = array_map(
            static fn (string $translation, ?string $meaning): string => "- \"{$translation}\": ".($meaning ?? 'no meaning given'),
            $term['translations'],
            array_pad($term['meanings'] ?? [], count($term['translations']), null),
        );

        return "**Meaning of each wording:**\n".implode("\n", $lines)."\n\n";
    }
}
