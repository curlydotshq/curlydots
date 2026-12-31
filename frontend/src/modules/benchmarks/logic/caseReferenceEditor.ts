import type { CaseReference } from "../types"

interface EditReferenceState {
  mode: "edit"
  referenceId: string
  expectedText: string
  draft: string
}

interface RemoveReferenceState {
  mode: "remove"
  referenceId: string
  expectedText: string
}

interface AddReferenceState {
  mode: "add"
  draft: string
}

type ReferenceEditorState = EditReferenceState | RemoveReferenceState | AddReferenceState

/**
 * The expected text is captured when editing starts, so a background refresh can
 * never make a save or removal silently apply to text the user has not seen.
 */
const startEditing = (reference: CaseReference): EditReferenceState => ({
  mode: "edit",
  referenceId: reference.id,
  expectedText: reference.text,
  draft: reference.text,
})

const startRemoving = (reference: CaseReference): RemoveReferenceState => ({
  mode: "remove",
  referenceId: reference.id,
  expectedText: reference.text,
})

const startAdding = (): AddReferenceState => ({ mode: "add", draft: "" })

const withDraft = (editor: ReferenceEditorState, draft: string): ReferenceEditorState =>
  editor.mode === "remove" ? editor : { ...editor, draft }

const editorReferenceId = (editor: ReferenceEditorState | null): string | null =>
  editor === null || editor.mode === "add" ? null : editor.referenceId

interface ActionSession {
  begin: () => number
  invalidate: () => void
  isCurrent: (token: number) => boolean
}

/**
 * Responses that arrive after the modal was closed, reopened or switched to another
 * case belong to an outdated session and must not touch the visible editor state.
 */
const createActionSession = (): ActionSession => {
  let current = 0

  return {
    begin: () => current,
    invalidate: () => {
      current += 1
    },
    isCurrent: (token) => token === current,
  }
}

const replaceCase = <TCase extends { id: string }>(cases: TCase[], updated: TCase): TCase[] =>
  cases.map((item) => (item.id === updated.id ? updated : item))

export type { ActionSession, AddReferenceState, EditReferenceState, ReferenceEditorState, RemoveReferenceState }
export {
  createActionSession,
  editorReferenceId,
  replaceCase,
  startAdding,
  startEditing,
  startRemoving,
  withDraft,
}
