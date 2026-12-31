<?php

namespace App\Modules\Translations\Services;

/** Conservative admission to the paid glossary. */
final class MultilingualGlossaryCandidates
{
    public function __construct(private LocalTermExtractor $local) {}

    // Generic UI words get no priority merely for appearing on many screens.
    private const COMMON = [
        'en' => 'use keep make add new create delete remove set get show open close start next back view more make change enter select click choose save edit page day time hour minute first last name see read find need try may want like good one basic guide step now well check let learn take give look work go follow share text link send',
        'de' => 'neu anzeigen öffnen schließen weiter zurück erstellen hinzufügen löschen wählen speichern bearbeiten starten ändern seite mehr alle bitte jetzt hier zeit name klicken auswählen senden',
        'es' => 'nuevo nueva crear añadir abrir eliminar guardar editar mostrar siguiente volver más',
        'fr' => 'nouveau nouvelle créer ajouter ouvrir fermer supprimer enregistrer modifier afficher suivant retour',
        'it' => 'nuovo nuova creare aggiungi apri salva modifica mostra avanti indietro',
        'nl' => 'nieuw nieuwe toevoegen openen opslaan bewerken tonen volgende terug',
        'pt' => 'novo nova criar adicionar abrir excluir salvar editar mostrar seguinte voltar',
    ];

    /**
     * @param  array<array-key, array<array-key, string>>  $uncovered
     * @param  array<array-key, list<string>>  $rows
     * @param  array<array-key, string>  $sources
     * @param  array<array-key, string>  $pending
     * @param  array<string, true>  $merged
     * @return array<array-key, array<array-key, string>>
     */
    public function select(array $uncovered, array $rows, array $sources, array $pending, array $merged, string $language, bool $requireEvidence): array
    {
        $common = array_flip(explode(' ', self::COMMON[strtolower(explode('-', $language)[0])] ?? ''));
        $contexts = [];
        $features = [];
        $keys = [];
        $sizes = [];
        $labels = [];
        foreach ($rows as $key => $terms) {
            // Different counts, placeholders, case and punctuation don't constitute new evidence.
            $features[$key] = explode('.', (string) $key, 2)[0];
            $sizes[$features[$key]] = ($sizes[$features[$key]] ?? 0) + 1;
            $keywords = preg_replace('/(?<=\p{Ll})(?=\p{Lu})/u', ' ', (string) $key);
            $keys[$key] = array_flip(preg_split('/[^\p{L}]++/u', mb_strtolower($keywords ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            // Nouns alone collapse distinct actions like "Add project" and "Edit project".
            $text = $this->local->visibleText($sources[$key]);
            $contexts[$key] = sha1(trim(mb_strtolower(preg_replace('/[^\p{L}\p{M}]++/u', ' ', $text) ?? '')));
        }
        $total = count(array_unique($contexts));
        $rank = [];
        $examples = [];
        foreach ($uncovered as $term => $texts) {
            $term = (string) $term;
            if (isset($common[$term]) || ! preg_match('/^[\p{L}\p{M}]+(?:[ ་-][\p{L}\p{M}]+)?$/uD', $term)
                || (mb_strlen($term) < ($requireEvidence ? 4 : 3) && ! preg_match('/[\p{Ethiopic}\p{Han}\p{Hangul}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u', $term))) {
                continue;
            }

            $seen = [];
            $needed = [];
            $label = false;
            $short = [];
            $byFeature = [];
            $keyHits = 0;
            $caps = 0;
            foreach ($texts as $key => $text) {
                $context = $contexts[$key];
                if (isset($pending[$key])) {
                    $needed[$context] = true;
                }
                if (! isset($seen[$context])) {
                    $feature = $features[$key];
                    $byFeature[$feature] = ($byFeature[$feature] ?? 0) + 1;
                    $keyHits += (int) isset($keys[$key][$term]);
                    if (strlen($text) <= 1024 && preg_match('/(?<!\p{L})'.preg_quote(mb_strtoupper($term), '/').'(?!\p{L})/u', $text)
                        && mb_strtoupper($term) !== $term) {
                        $caps++;
                    }
                    $seen[$context] = $key;
                }
                if (count($rows[$key]) <= 4 && strlen($text) <= 256 && mb_strlen($text) <= 64) {
                    $labels[$key] ??= RustTermExtractor::label($text);
                    $label = $label || $labels[$key] === $term;
                    $short[$context] = true;
                }
            }

            $frequency = count($seen);
            $acronym = $caps >= 2 && $caps >= $frequency / 2;
            $evidence = $label || isset($merged[$term]) || $acronym || $keyHits >= 2;
            if ($frequency < 3 || count($needed) < 2
                || ($requireEvidence && (! $evidence || count($short) < 2))
                || ($total >= 10 && $frequency > $total / 3)) {
                continue;
            }

            // Compare local density in feature namespaces with the project background.
            // Ignore singleton keys and smooth small groups to avoid rewarding random IDs.
            $specificity = 0.0;
            foreach ($byFeature as $feature => $hits) {
                if ($hits >= 3 && $sizes[$feature] < count($rows)) {
                    $specificity = max($specificity, log(1 + $hits * $total / (($sizes[$feature] + 20) * $frequency)));
                }
            }
            $score = 4 * (int) $acronym + 2 * (int) $label
                + 2 * (int) (preg_match('/[ ་-]/u', $term) === 1)
                + min(3, log(1 + $keyHits)) + min(3, $specificity)
                + log(1 + min(count($needed), 20)) + min(1.0, mb_strlen($term) / 10);
            $rank[$term] = [$score, $frequency];
            $examples[$term] = array_intersect_key($texts, array_flip($seen));
        }

        arsort($rank);
        $selected = [];
        $parts = [];
        foreach (array_keys($rank) as $term) {
            if (isset($parts[$term])) {
                continue;
            }
            $selected[$term] = $examples[$term];
            foreach (preg_split('/[ ་-]/u', (string) $term) ?: [] as $part) {
                $parts[$part] = true;
            }

        }

        return $selected;
    }
}
