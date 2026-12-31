import type { CaseReference } from "../types"
import type { ReferenceEditorState } from "./caseReferenceEditor"

const MAX_REFERENCE_LENGTH = 10_000

const MAX_REFERENCES = 10

/**
 * The last reference of a case cannot be removed; it has to be edited instead.
 * The server enforces the same rule.
 */
const canRemoveReference = (references: Pick<CaseReference, "id">[]): boolean => references.length > 1

const canAddReference = (references: Pick<CaseReference, "id">[]): boolean => references.length < MAX_REFERENCES

const textProblem = (text: string, others: Pick<CaseReference, "text">[]): string | null => {
  if (text === "") {
    return "Reference text cannot be empty."
  }

  if (text.length > MAX_REFERENCE_LENGTH) {
    return `Reference text may not be longer than ${MAX_REFERENCE_LENGTH} characters.`
  }

  const isDuplicate = others.some((other) => other.text.trim() === text)

  return isDuplicate ? "Another reference of this case already has this text." : null
}

/**
 * Client-side mirror of the server rules for editing a reference text.
 */
const referenceEditProblem = (
  draft: string,
  reference: Pick<CaseReference, "id">,
  references: Pick<CaseReference, "id" | "text">[],
): string | null =>
  textProblem(
    draft.trim(),
    references.filter((other) => other.id !== reference.id),
  )

/**
 * Client-side mirror of the server rules for adding an alternative reference.
 */
const referenceAddProblem = (draft: string, references: Pick<CaseReference, "id" | "text">[]): string | null => {
  if (!canAddReference(references)) {
    return `A case can have at most ${MAX_REFERENCES} references.`
  }

  return textProblem(draft.trim(), references)
}

const isReferenceUnchanged = (draft: string, reference: Pick<CaseReference, "text">): boolean =>
  draft.trim() === reference.text.trim()

/**
 * An edit is unchanged when the draft matches the text captured when editing began.
 */
const isEditorUnchanged = (editor: ReferenceEditorState | null): boolean =>
  editor?.mode === "edit" && isReferenceUnchanged(editor.draft, { text: editor.expectedText })

const editorProblem = (editor: ReferenceEditorState | null, references: CaseReference[]): string | null => {
  if (editor === null || editor.mode === "remove") {
    return null
  }

  if (editor.mode === "add") {
    return referenceAddProblem(editor.draft, references)
  }

  return referenceEditProblem(editor.draft, { id: editor.referenceId }, references)
}

const canSaveEditor = (editor: ReferenceEditorState | null, references: CaseReference[]): boolean =>
  editor !== null && editor.mode !== "remove" && editorProblem(editor, references) === null && !isEditorUnchanged(editor)

export {
  canAddReference,
  canRemoveReference,
  canSaveEditor,
  editorProblem,
  isEditorUnchanged,
  isReferenceUnchanged,
  MAX_REFERENCE_LENGTH,
  MAX_REFERENCES,
  referenceAddProblem,
  referenceEditProblem,
}
