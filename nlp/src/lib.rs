//! Corpus-level matching for terms already segmented and normalized by CurlyDots.
use rust_stemmers::{Algorithm, Stemmer};
use std::collections::{HashMap, HashSet};

fn algorithm(code: &str) -> Option<Algorithm> {
    use Algorithm::*;
    Some(match code {
        "cs" => Czech,
        "da" => Danish,
        "fi" => Finnish,
        "no" => Norwegian,
        "pl" => Polish,
        "ro" => Romanian,
        "ru" => Russian,
        "tr" => Turkish,
        "uk" => Ukrainian,
        _ => return None,
    })
}

/// The output is aligned to the input. Null drops a stop word. Stems are
/// internal grouping keys only. Never return an invented word to the prompt.
pub fn representatives<'a>(code: &str, words: &'a [String]) -> Option<Vec<Option<&'a str>>> {
    if !(2..=3).contains(&code.len()) || !code.bytes().all(|b| b.is_ascii_lowercase()) {
        return None;
    }
    let code = if code == "nb" { "no" } else { code };
    let mut stop: HashSet<_> = stop_words::lookup(code)
        .unwrap_or_default()
        .iter()
        .copied()
        .collect();
    // Only hand-checked UI forms. Unknown words retain their observed spelling.
    let mut dictionary = HashMap::new();
    for row in include_str!("forms.txt").lines() {
        let mut fields = row.split_whitespace();
        if fields.next() == Some(code) {
            let base = fields.clone().next()?;
            for form in fields {
                dictionary.insert(form, base);
            }
        }
    }
    // The pinned ISO lists omit these common function words.
    match code {
        "uk" => {
            stop.insert("на");
        }
        "ro" => {
            stop.insert("și");
        }
        _ => {}
    }
    let stemmer = algorithm(code).map(Stemmer::create);
    let mut groups = HashMap::new();
    let mut keys = Vec::with_capacity(words.len());
    for word in words {
        if stop.contains(word.as_str()) {
            keys.push(None);
            continue;
        }
        let mut key = word.as_str();
        if let Some(base) = dictionary.get(key) {
            key = base;
        } else if let Some(ref s) = stemmer {
            if word.len() <= 160 && word.chars().all(char::is_alphabetic) {
                let stem = s.stem(word);
                // Only group short suffix changes. Avoid grouping terms that
                // merely share a prefix, or stems the algorithm rewrote.
                if stem.chars().count() >= 4 {
                    if let Some(rest) = word.strip_prefix(stem.as_ref()) {
                        if rest.chars().count() <= 4 && !dictionary.contains_key(stem.as_ref()) {
                            key = &word[..stem.len()];
                        }
                    }
                }
            }
        }
        let rank = (key != word, word.chars().count(), word.as_str());
        let best = groups.entry(key).or_insert(rank);
        *best = rank.min(*best);
        keys.push(Some(key));
    }
    Some(keys.into_iter().map(|k| k.map(|v| groups[v].2)).collect())
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn stable_real_words() {
        let words = ["проекты", "проект", "для", "проектами", "проекторы"].map(String::from);
        let result = representatives("ru", &words).unwrap();
        assert_eq!(
            result,
            [
                Some("проект"),
                Some("проект"),
                None,
                Some("проект"),
                Some("проекторы")
            ]
        );
        let mut reversed = words.clone();
        reversed.reverse();
        assert!(representatives("ru", &reversed)
            .unwrap()
            .into_iter()
            .rev()
            .eq(result));
    }
    #[test]
    fn keep_distinct_products_and_long_suffixes() {
        for (code, first, second) in [
            ("sv", "projekt", "projektor"),
            ("ca", "projecte", "projector"),
            ("tr", "proje", "projelerimizden"),
        ] {
            let input = [first, second].map(String::from);
            assert_eq!(
                representatives(code, &input).unwrap(),
                [Some(first), Some(second)]
            );
        }
    }

    #[test]
    fn dictionary_forms_and_exact_fallback() {
        for row in include_str!("forms.txt").lines() {
            let mut fields = row.split_whitespace();
            let code = fields.next().unwrap();
            let forms: Vec<_> = fields.map(String::from).collect();
            let expected = vec![Some(forms[0].as_str()); forms.len()];
            assert_eq!(representatives(code, &forms).unwrap(), expected, "{row}");
        }
        let words = ["orð", "orðin"].map(String::from);
        assert_eq!(
            representatives("is", &words).unwrap(),
            [Some("orð"), Some("orðin")]
        );
    }

    #[test]
    fn fail_closed() {
        assert_eq!(representatives("bad-tag", &[]), None);
        for code in stop_words::available_languages() {
            let input = ["ui2", "12345", "🌎", "x", "", "a-b"].map(String::from);
            for word in representatives(code, &input).unwrap().into_iter().flatten() {
                assert!(input.iter().any(|w| w == word));
            }
        }
    }
}
