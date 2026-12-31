import type { GlossaryEntryData, GlossarySenseData } from "../../../types/generated"
import type { GlossaryDraft } from "../api/glossary"

const MAX_SENSES = 5

const emptySense = (): GlossarySenseData => ({ translation: "", meaning: null })

/** An editable copy of the entry, or an empty one for the given languages. */
const entryDraft = (entry: GlossaryEntryData | null, sourceLanguage: string, targetLanguage: string): GlossaryDraft =>
  entry
    ? {
        source_language: entry.source_language,
        target_language: entry.target_language,
        term: entry.term,
        senses: entry.senses.map((sense) => ({ ...sense })),
      }
    : { source_language: sourceLanguage, target_language: targetLanguage, term: "", senses: [emptySense()] }

/** The first message of each field the server refused. */
const fieldErrors = (errors: Record<string, string[]> = {}): Record<string, string> =>
  Object.fromEntries(Object.entries(errors).flatMap(([field, [message]]) => (message ? [[field, message]] : [])))

export { emptySense, entryDraft, fieldErrors, MAX_SENSES }
