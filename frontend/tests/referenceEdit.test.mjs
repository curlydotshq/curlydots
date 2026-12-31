import assert from "node:assert/strict"
import { describe, test } from "node:test"

import {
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
} from "../src/modules/benchmarks/logic/referenceEdit.ts"
import {
  createActionSession,
  editorReferenceId,
  replaceCase,
  startAdding,
  startEditing,
  startRemoving,
  withDraft,
} from "../src/modules/benchmarks/logic/caseReferenceEditor.ts"

const reference = (id, text, status = "unverified") => ({
  id,
  text,
  status,
  origin: "authored",
  provenance: null,
  added_in_version: 1,
  approved_by_user_id: null,
  approved_by_name: null,
  approved_at: null,
  source_result_id: null,
})

const wrong = reference("ref-1", "Projekt loeschen falsch", "human_verified")
const good = reference("ref-2", "Projekt entfernen")

void describe("reference editing", () => {
  void test("only references with a sibling can be removed", () => {
    assert.equal(canRemoveReference([wrong, good]), true)
    assert.equal(canRemoveReference([good]), false)
    assert.equal(canRemoveReference([]), false)
  })

  void test("blank, oversized and duplicate texts are rejected", () => {
    assert.equal(referenceEditProblem("   ", wrong, [wrong, good]), "Reference text cannot be empty.")
    assert.match(referenceEditProblem("a".repeat(MAX_REFERENCE_LENGTH + 1), wrong, [wrong, good]) ?? "", /longer than 10000/)
    assert.equal(
      referenceEditProblem("  Projekt entfernen ", wrong, [wrong, good]),
      "Another reference of this case already has this text.",
    )
  })

  void test("valid corrections and the unchanged own text are not reported as problems", () => {
    assert.equal(referenceEditProblem("Projekt löschen", wrong, [wrong, good]), null)
    assert.equal(referenceEditProblem("Projekt loeschen falsch", wrong, [wrong, good]), null)
  })

  void test("whitespace-only changes count as unchanged", () => {
    assert.equal(isReferenceUnchanged("  Projekt loeschen falsch  ", wrong), true)
    assert.equal(isReferenceUnchanged("Projekt löschen", wrong), false)
  })
})

const fullReferences = Array.from({ length: MAX_REFERENCES }, (_entry, index) => reference(`full-${index}`, `Text ${index}`))

void describe("adding alternatives", () => {
  void test("alternatives can be added until the limit of ten", () => {
    assert.equal(canAddReference([wrong, good]), true)
    assert.equal(canAddReference(fullReferences.slice(1)), true)
    assert.equal(canAddReference(fullReferences), false)
  })

  void test("blank, oversized, duplicate and over-limit alternatives are rejected", () => {
    assert.equal(referenceAddProblem("  \n ", [wrong, good]), "Reference text cannot be empty.")
    assert.match(referenceAddProblem("a".repeat(MAX_REFERENCE_LENGTH + 1), [wrong, good]) ?? "", /longer than 10000/)
    assert.equal(referenceAddProblem(" Projekt entfernen ", [wrong, good]), "Another reference of this case already has this text.")
    assert.equal(
      referenceAddProblem("Projekt loeschen falsch", [wrong, good]),
      "Another reference of this case already has this text.",
      "verified references count as duplicates too",
    )
    assert.equal(referenceAddProblem("Ganz neu", fullReferences), "A case can have at most 10 references.")
  })

  void test("a new distinct alternative is valid", () => {
    assert.equal(referenceAddProblem("  Projekt verwerfen ", [wrong, good]), null)
    assert.equal(referenceAddProblem("a".repeat(MAX_REFERENCE_LENGTH), [wrong, good]), null)
  })
})

void describe("inline reference editor", () => {
  void test("editing captures the text shown when it starts", () => {
    const editor = startEditing(wrong)
    assert.deepEqual(editor, { mode: "edit", referenceId: "ref-1", expectedText: "Projekt loeschen falsch", draft: "Projekt loeschen falsch" })

    const changed = withDraft(editor, "Projekt löschen")
    assert.equal(changed.expectedText, "Projekt loeschen falsch", "the expected text never follows the draft")
    assert.equal(editor.draft, "Projekt loeschen falsch", "drafts are updated immutably")
  })

  void test("an unchanged edit cannot be saved but a corrected one can", () => {
    const editor = startEditing(wrong)
    assert.equal(isEditorUnchanged(editor), true)
    assert.equal(canSaveEditor(editor, [wrong, good]), false)
    assert.equal(canSaveEditor(withDraft(editor, "  Projekt loeschen falsch "), [wrong, good]), false)
    assert.equal(canSaveEditor(withDraft(editor, "Projekt entfernen"), [wrong, good]), false)
    assert.equal(editorProblem(withDraft(editor, "Projekt entfernen"), [wrong, good]), "Another reference of this case already has this text.")
    assert.equal(canSaveEditor(withDraft(editor, "Projekt löschen"), [wrong, good]), true)
  })

  void test("adding starts blank and only saves valid new text", () => {
    const editor = startAdding()
    assert.deepEqual(editor, { mode: "add", draft: "" })
    assert.equal(isEditorUnchanged(editor), false)
    assert.equal(canSaveEditor(editor, [wrong, good]), false)
    assert.equal(canSaveEditor(withDraft(editor, "Projekt verwerfen"), [wrong, good]), true)
    assert.equal(canSaveEditor(withDraft(editor, "Projekt verwerfen"), fullReferences), false)
  })

  void test("removal targets the reference with the text that was shown and has no draft", () => {
    const editor = startRemoving(good)
    assert.deepEqual(editor, { mode: "remove", referenceId: "ref-2", expectedText: "Projekt entfernen" })
    assert.equal(withDraft(editor, "ignored"), editor)
    assert.equal(editorProblem(editor, [wrong, good]), null)
    assert.equal(canSaveEditor(editor, [wrong, good]), false)
  })

  void test("only edit and remove editors belong to a specific reference", () => {
    assert.equal(editorReferenceId(null), null)
    assert.equal(editorReferenceId(startAdding()), null)
    assert.equal(editorReferenceId(startEditing(good)), "ref-2")
    assert.equal(editorReferenceId(startRemoving(wrong)), "ref-1")
  })
})

void describe("case action sessions", () => {
  void test("a response from an earlier session is no longer current", () => {
    const session = createActionSession()
    const first = session.begin()
    assert.equal(session.isCurrent(first), true)

    session.invalidate()
    assert.equal(session.isCurrent(first), false, "closing or switching the case invalidates pending actions")
    assert.equal(session.isCurrent(session.begin()), true)
  })

  void test("updated cases replace only their own row", () => {
    const caseA = { id: "case-a", references: [wrong] }
    const caseB = { id: "case-b", references: [good] }
    const updatedA = { id: "case-a", references: [wrong, good] }

    assert.deepEqual(replaceCase([caseA, caseB], updatedA), [updatedA, caseB])
    assert.deepEqual(replaceCase([caseB], updatedA), [caseB], "a case that is not listed is ignored")
  })
})
