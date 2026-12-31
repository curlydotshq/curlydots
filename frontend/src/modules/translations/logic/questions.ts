import type { TranslationQuestionData } from "../../../types/generated"

interface ContextSnippet {
  location: string
  code: string
}

const textField = (value: unknown): string => (typeof value === "string" ? value : "")

const snippet = (item: unknown): ContextSnippet => {
  if (typeof item === "string") {
    return { location: "", code: item }
  }
  if (typeof item !== "object" || item === null) {
    return { location: "", code: "" }
  }
  const { filePath, lineNumber, snippet: code } = item as Record<string, unknown>
  const line = typeof lineNumber === "number" ? `:${lineNumber}` : ""
  return { location: `${textField(filePath)}${line}`, code: textField(code) }
}

/** The CLI stores a key's code usages as a JSON list; context written elsewhere is plain text. */
const contextSnippets = (context: string | null): ContextSnippet[] => {
  if (!context?.trim()) {
    return []
  }
  let parsed: unknown
  try {
    parsed = JSON.parse(context)
  } catch {
    return [{ location: "", code: context }]
  }
  return Array.isArray(parsed)
    ? parsed.map(snippet).filter(({ location, code }) => location !== "" || code !== "")
    : [{ location: "", code: context }]
}

const pendingLanguages = (question: TranslationQuestionData): string[] => [
  ...new Set(
    question.keys.flatMap(({ translations }) =>
      translations.filter(({ effect }) => effect === "pending").map(({ language_code }) => language_code),
    ),
  ),
]

/** The question to show once this one is answered or dismissed: the one below it, else the first other one. */
const nextQuestionId = (questions: Pick<TranslationQuestionData, "id">[], id: string): string | undefined => {
  const index = questions.findIndex((question) => question.id === id)
  return (questions[index + 1] ?? questions.find((question) => question.id !== id))?.id
}

export { contextSnippets, nextQuestionId, pendingLanguages }
