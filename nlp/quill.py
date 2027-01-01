"""Offline glossary extraction with lazylabo/Quill Morph Lite (CC BY-SA 4.0)."""
import json
import os
import signal
import sys
import unicodedata
from pathlib import Path

MODEL = Path(__file__).resolve().parent / "target" / "quill"
# ONNX Runtime otherwise reports usage to Microsoft. It reads this when it loads.
os.environ["ORT_DISABLE_TELEMETRY"] = "1"
sys.path[:0] = [str(MODEL), str(MODEL / "packages")]
from inference import QuillMorph


def word_text(value):
    parts = value.split(" ")
    return len(parts) <= 2 and all(single_word(part) for part in parts)


def single_word(value):
    # Combining marks are part of words in e.g. Hindi and Thai.
    return value and value[0].isalpha() and all(
        c.isalpha() or unicodedata.category(c).startswith("M") for c in value
    )


def candidates(text, sentences, language):
    terms = set()
    for sentence in sentences:
        previous = None
        for token in sentence.tokens:
            for word in token.words:
                form, lemma = word.form.lower(), word.lemma.lower()
                if word.upos not in {"NOUN", "PROPN", "ADJ"} or not word_text(form):
                    previous = None
                    continue
                if not word_text(lemma):
                    lemma = form
                if word.upos != "ADJ":
                    terms.add((lemma, form))
                if previous:
                    end, pos, first, base = previous
                    gap = text[end:token.start]
                    if "NOUN" in (pos, word.upos) and (not gap or gap.isspace()):
                        # Keep script spacing and grammatical agreement in observed phrases.
                        phrase = first + (" " if gap else "") + form
                        term = base + " " + lemma if language == "en" and gap else phrase
                        if word_text(term) and word_text(phrase):
                            terms.add((term, phrase))
                previous = None if token.is_mwt else (token.end, word.upos, form, lemma)
    return sorted(terms)


def analyze(model, batch, language):
    try:
        results = model.analyze_batch(batch, lang=language, run_xpos=False, run_feats=False)
        return [candidates(text, sentences, language)
                for text, sentences in zip(batch, results, strict=True)]
    except Exception:
        # Isolate a malformed message. Never send text or exception details to logs.
        if len(batch) == 1:
            print("Quill skipped one invalid message", file=sys.stderr)
            return [None]
        middle = len(batch) // 2
        return analyze(model, batch[:middle], language) + analyze(model, batch[middle:], language)


def extract(texts, language):
    model = QuillMorph.from_pretrained(str(MODEL), backend="onnx", threads=1)
    start = 0
    while start < len(texts):
        end = start
        size = 0
        while end < len(texts) and end - start < 64:
            if end > start and size + len(texts[end]) > 4096:
                break
            size += len(texts[end])
            end += 1
        for row in analyze(model, texts[start:end], language):
            print(json.dumps(row, ensure_ascii=False))
        sys.stdout.flush()
        start = end


if __name__ == "__main__":
    # The caller stops a run after 35 seconds. This ends it even when the caller was killed.
    signal.alarm(40)
    extract(json.load(sys.stdin), sys.argv[1])
