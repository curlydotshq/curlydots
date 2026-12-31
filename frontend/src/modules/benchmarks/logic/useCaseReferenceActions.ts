import { computed, ref, watch } from "vue"
import { addReference, removeReference, updateReference, verifyReference } from "../api/benchmarks"
import type { ApiEnvelope, BenchmarkCase, CaseReference } from "../types"
import { readApiError } from "./apiErrors"
import { createActionSession, editorReferenceId, startAdding, startEditing, startRemoving, withDraft } from "./caseReferenceEditor"
import type { ReferenceEditorState } from "./caseReferenceEditor"
import { canSaveEditor, editorProblem, isEditorUnchanged } from "./referenceEdit"

interface CaseReferenceActionsOptions {
  teamSlug: () => string
  datasetId: () => string
  benchmarkCase: () => BenchmarkCase | null
  onUpdated: (updated: BenchmarkCase, message: string) => void
}

interface ActionError {
  target: string
  message: string
}

interface CaseTarget {
  teamSlug: string
  datasetId: string
  caseId: string
}

interface RunOptions {
  target: string
  fallback: string
  request: () => Promise<ApiEnvelope<BenchmarkCase>>
}

const ADD_TARGET = "add"

/**
 * Inline add, edit, remove and verify actions for the references of one open case.
 * Only one editor is active at a time; closing or switching the case discards drafts.
 */
const useCaseReferenceActions = (options: CaseReferenceActionsOptions) => {
  const editor = ref<ReferenceEditorState | null>(null)
  const busyTarget = ref<string | null>(null)
  const actionError = ref<ActionError | null>(null)
  const session = createActionSession()

  const references = computed<CaseReference[]>(() => options.benchmarkCase()?.references ?? [])
  const problem = computed(() => editorProblem(editor.value, references.value))
  const isUnchanged = computed(() => isEditorUnchanged(editor.value))
  const canSave = computed(() => canSaveEditor(editor.value, references.value))
  const activeReferenceId = computed(() => editorReferenceId(editor.value))
  const isAdding = computed(() => editor.value?.mode === "add")
  const isLocked = computed(() => editor.value !== null || busyTarget.value !== null)

  const reset = (): void => {
    session.invalidate()
    editor.value = null
    busyTarget.value = null
    actionError.value = null
  }

  watch(() => options.benchmarkCase()?.id ?? null, reset)

  const errorFor = (target: string): string | null =>
    actionError.value?.target === target ? actionError.value.message : null

  const setDraft = (draft: string): void => {
    if (editor.value) {
      editor.value = withDraft(editor.value, draft)
    }
  }

  const begin = (next: ReferenceEditorState): void => {
    actionError.value = null
    editor.value = next
  }

  const cancel = (): void => {
    if (busyTarget.value === null) {
      editor.value = null
      actionError.value = null
    }
  }

  const run = async (action: RunOptions): Promise<void> => {
    const token = session.begin()
    busyTarget.value = action.target
    actionError.value = null

    try {
      const response = await action.request()
      options.onUpdated(response.data, response.message ?? action.fallback)
      if (session.isCurrent(token)) {
        editor.value = null
      }
    } catch (error) {
      const details = await readApiError(error, action.fallback)
      if (session.isCurrent(token) && !details.isAbort) {
        actionError.value = { target: action.target, message: details.message }
      }
    } finally {
      if (session.isCurrent(token)) {
        busyTarget.value = null
      }
    }
  }

  const target = (): CaseTarget | null => {
    const benchmarkCase = options.benchmarkCase()

    return benchmarkCase
      ? { teamSlug: options.teamSlug(), datasetId: options.datasetId(), caseId: benchmarkCase.id }
      : null
  }

  const save = async (): Promise<void> => {
    const current = editor.value
    const caseTarget = target()
    if (!current || !caseTarget || current.mode === "remove" || !canSave.value) {
      return
    }

    const text = current.draft.trim()

    if (current.mode === "add") {
      await run({
        target: ADD_TARGET,
        fallback: "Failed to add the reference.",
        request: async () => addReference({ ...caseTarget, text }),
      })
      return
    }

    await run({
      target: current.referenceId,
      fallback: "Failed to save the reference.",
      request: async () =>
        updateReference({ ...caseTarget, referenceId: current.referenceId, expectedText: current.expectedText, text }),
    })
  }

  const confirmRemove = async (): Promise<void> => {
    const current = editor.value
    const caseTarget = target()
    if (current?.mode !== "remove" || !caseTarget) {
      return
    }

    await run({
      target: current.referenceId,
      fallback: "Failed to remove the reference.",
      request: async () =>
        removeReference({ ...caseTarget, referenceId: current.referenceId, expectedText: current.expectedText }),
    })
  }

  const verify = async (reference: CaseReference): Promise<void> => {
    const caseTarget = target()
    if (!caseTarget || isLocked.value) {
      return
    }

    await run({
      target: reference.id,
      fallback: "Failed to verify the reference.",
      request: async () => verifyReference({ ...caseTarget, referenceId: reference.id, expectedText: reference.text }),
    })
  }

  return {
    ADD_TARGET,
    activeReferenceId,
    busyTarget,
    canSave,
    cancel,
    confirmRemove,
    editor,
    errorFor,
    isAdding,
    isLocked,
    isUnchanged,
    problem,
    reset,
    save,
    setDraft,
    startAdd: () => begin(startAdding()),
    startEdit: (reference: CaseReference) => begin(startEditing(reference)),
    startRemove: (reference: CaseReference) => begin(startRemoving(reference)),
    verify,
  }
}

export default useCaseReferenceActions
