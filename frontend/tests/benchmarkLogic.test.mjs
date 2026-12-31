import assert from "node:assert/strict"
import { describe, test } from "node:test"

import {
  directionLabel,
  formatCost,
  formatLatency,
  formatShare,
  formatTokens,
  verdictLabel,
} from "../src/modules/benchmarks/logic/format.ts"
import { inferImportFormat, sampleFor } from "../src/modules/benchmarks/logic/importSample.ts"
import { latestCompletedRun, pipelineLabel, setupChecklist } from "../src/modules/benchmarks/logic/overview.ts"
import {
  cloneDraft,
  draftForDuplicate,
  draftFromPreset,
  emptyStage,
  hasUnknownRates,
  stagesForSave,
  validatePipelineDraft,
} from "../src/modules/benchmarks/logic/pipelineDraft.ts"
import {
  canApproveReference,
  canMarkPreferenceOnly,
  emptyReviewDraft,
  normalizeReviewDraft,
  reviewPayload,
} from "../src/modules/benchmarks/logic/reviewDraft.ts"

const providers = ["openai", "anthropic"]

const pipeline = () => ({
  id: "pipeline-1",
  name: "Draft and review",
  description: null,
  version: 3,
  updated_at: null,
  stages: [
    { ...emptyStage("translate", "openai", "gpt-5.1"), input_price_per_million: 1.25, output_price_per_million: 10 },
    { ...emptyStage("review", "anthropic", "claude-sonnet-4-5"), instructions: "Fix meaning only." },
  ],
})

const result = (overrides = {}) => ({
  id: "result-1",
  final_translation: "Speichere deine Änderungen.",
  case_still_exists: true,
  ...overrides,
})

const run = (overrides = {}) => ({
  id: "run-abcdef-123",
  status: "completed",
  pipeline: { id: "pipeline-xyz-1", name: "Single", version: 2, stages: [{ model: "gpt-5.1" }, { model: "claude-x" }] },
  summary: { total: 2, finished: 2, reviewed: 0 },
  ...overrides,
})

void describe("pipeline drafts", () => {
  void test("duplicates are independent copies without an id", () => {
    const original = pipeline()
    const duplicate = draftForDuplicate(original)

    duplicate.stages[0].model = "changed-model"
    duplicate.stages.push(emptyStage("review", "openai", "gpt-x"))

    assert.equal(duplicate.id, null)
    assert.equal(duplicate.name, "Draft and review (copy)")
    assert.equal(original.stages[0].model, "gpt-5.1")
    assert.equal(original.stages.length, 2)
  })

  void test("preset and draft clones never share stage objects", () => {
    const preset = { key: "single_model", name: "Single model", description: "One call.", stages: [emptyStage("translate", "openai", "gpt-5.1")] }
    const fromPreset = draftFromPreset(preset)
    const cloned = cloneDraft(fromPreset)

    cloned.stages[0].provider = "anthropic"
    fromPreset.stages[0].model = "other"

    assert.equal(preset.stages[0].model, "gpt-5.1")
    assert.equal(preset.stages[0].provider, "openai")
    assert.equal(cloned.stages[0].model, "gpt-5.1")
    assert.notEqual(cloned.stages[0], fromPreset.stages[0])
  })

  void test("valid drafts have no problems", () => {
    assert.deepEqual(validatePipelineDraft({ id: null, name: "Valid", description: "", stages: pipeline().stages }, providers, 3), [])
  })

  void test("invalid model ids, providers, stage order, prices and stage counts are reported", () => {
    const problems = validatePipelineDraft(
      {
        id: null,
        name: "  ",
        description: "",
        stages: [
          { ...emptyStage("review", "unknown", "bad model id!"), input_price_per_million: -1 },
          emptyStage("translate", "openai", "anthropic/claude-sonnet-4.5"),
        ],
      },
      providers,
      3,
    )

    assert.ok(problems.includes("Name is required."))
    assert.ok(problems.includes("Stage 1 must translate."))
    assert.ok(problems.includes("Stage 1: choose a supported provider."))
    assert.ok(problems.includes("Stage 1: enter a valid model id."))
    assert.ok(problems.includes("Stage 1: prices cannot be negative."))
    assert.ok(problems.includes("Stage 2 must review the previous draft."))
    assert.ok(!problems.some((problem) => problem.startsWith("Stage 2: enter a valid model id")))

    const tooMany = validatePipelineDraft(
      { id: null, name: "Long", description: "", stages: [emptyStage("translate", "openai", "a"), emptyStage("review", "openai", "b")] },
      providers,
      1,
    )
    assert.ok(tooMany.includes("A pipeline needs between 1 and 1 stages."))
    assert.ok(validatePipelineDraft({ id: null, name: "Empty", description: "", stages: [] }, providers, 3).length > 0)
  })

  void test("saved stages trim model ids and drop blank instructions", () => {
    const saved = stagesForSave([{ ...emptyStage("translate", "openai", "  gpt-5.1  "), instructions: "   " }])

    assert.equal(saved[0].model, "gpt-5.1")
    assert.equal(saved[0].instructions, null)
  })

  void test("unknown rates are detected per stage", () => {
    assert.equal(hasUnknownRates(pipeline().stages), true)
    assert.equal(hasUnknownRates([pipeline().stages[0]]), false)
  })
})

void describe("review drafts", () => {
  void test("references can only be approved for acceptable decisions on existing cases", () => {
    const draft = { ...emptyReviewDraft(result()), approveReference: true }

    assert.equal(canApproveReference({ ...draft, decision: "acceptable" }, result()), true)
    assert.equal(canApproveReference({ ...draft, decision: "minor" }, result()), false)
    assert.equal(canApproveReference({ ...draft, decision: "needs_context" }, result()), false)
    assert.equal(canApproveReference({ ...draft, decision: "acceptable" }, result({ case_still_exists: false })), false)
    assert.equal(canApproveReference({ ...draft, decision: "acceptable" }, null), false)
  })

  void test("preference-only notes are limited to acceptable decisions", () => {
    assert.equal(canMarkPreferenceOnly({ ...emptyReviewDraft(null), decision: "acceptable" }), true)
    assert.equal(canMarkPreferenceOnly({ ...emptyReviewDraft(null), decision: "major" }), false)
  })

  void test("normalization clears approval and preference when the decision is not acceptable", () => {
    const normalized = normalizeReviewDraft(
      { ...emptyReviewDraft(result()), decision: "major", approveReference: true, preferenceOnly: true },
      result(),
    )

    assert.equal(normalized.approveReference, false)
    assert.equal(normalized.preferenceOnly, false)
    assert.equal(normalized.decision, "major")
  })

  void test("payloads never approve references for unacceptable decisions", () => {
    const draft = emptyReviewDraft(result())
    assert.equal(reviewPayload(draft, result()), null)

    const majorPayload = reviewPayload(
      { ...emptyReviewDraft(result()), decision: "critical", approveReference: true, referenceText: "Anders", notes: "  " },
      result(),
    )
    assert.deepEqual(majorPayload, {
      decision: "critical",
      notes: null,
      preference_only: false,
      approve_reference: false,
      reference_text: null,
    })
  })

  void test("acceptable payloads carry the explicitly edited reference text", () => {
    const draft = emptyReviewDraft(result())
    assert.equal(draft.referenceText, "Speichere deine Änderungen.")

    const payload = reviewPayload(
      { ...draft, decision: "acceptable", approveReference: true, referenceText: "  Sichere deine Änderungen.  ", notes: " ok " },
      result(),
    )

    assert.equal(payload.approve_reference, true)
    assert.equal(payload.reference_text, "Sichere deine Änderungen.")
    assert.equal(payload.notes, "ok")
  })
})

void describe("formatting", () => {
  void test("unknown cost stays unknown and zero stays zero", () => {
    assert.equal(formatCost(null), "Unknown")
    assert.equal(formatCost(undefined), "Unknown")
    assert.equal(formatCost(0), "$0.00")
    assert.equal(formatCost(0.003), "$0.00300")
    assert.equal(formatCost(1.5), "$1.50")
  })

  void test("shares, tokens and latency distinguish missing values from zero", () => {
    assert.equal(formatShare(null), "—")
    assert.equal(formatShare(0), "0.0%")
    assert.equal(formatShare(0.125), "12.5%")
    assert.equal(formatTokens(null), "—")
    assert.equal(formatTokens(0), "0")
    assert.equal(formatTokens(12_345), "12,345")
    assert.equal(formatLatency(null), "—")
    assert.equal(formatLatency(0), "0 ms")
    assert.equal(formatLatency(1500), "1.5 s")
  })

  void test("labels for verdicts and directions", () => {
    assert.equal(verdictLabel(null), "Not judged")
    assert.equal(verdictLabel("needs_context"), "Needs context")
    assert.equal(directionLabel("en-de"), "EN → DE")
    assert.equal(directionLabel("all"), "All directions")
  })
})

void describe("overview", () => {
  void test("no latest run is fabricated when nothing completed", () => {
    assert.equal(latestCompletedRun([]), null)
    assert.equal(latestCompletedRun([run({ status: "running" }), run({ status: "cancelled" })]), null)
  })

  void test("the first completed run is used", () => {
    const completed = run({ id: "completed-run" })
    assert.equal(latestCompletedRun([run({ status: "pending" }), completed, run({ id: "older" })]), completed)
  })

  void test("blind labels hide pipeline names and models", () => {
    const blind = pipelineLabel(run(), true)

    assert.ok(!blind.includes("Single"))
    assert.ok(!blind.includes("gpt-5.1"))
    assert.equal(pipelineLabel(run(), false), "Single v2 (gpt-5.1 → claude-x)")
  })

  void test("setup checklist reflects missing datasets, pipelines and providers", () => {
    const setup = { providers: [{ key: "openai", configured: false }] }
    const empty = setupChecklist(setup, [], [])

    assert.deepEqual(empty.map((item) => item.done), [false, false, false])

    const ready = setupChecklist({ providers: [{ key: "openai", configured: true }] }, [{ case_count: 3 }], [pipeline()])
    assert.deepEqual(ready.map((item) => item.done), [true, true, true])
    assert.equal(setupChecklist(setup, [{ case_count: 0 }], [])[0].done, false)
  })
})

void describe("import samples", () => {
  void test("formats are inferred from file extensions only", () => {
    assert.equal(inferImportFormat("cases.json"), "json")
    assert.equal(inferImportFormat("cases.JSONL"), "jsonl")
    assert.equal(inferImportFormat("cases.ndjson"), "jsonl")
    assert.equal(inferImportFormat("cases.csv"), null)
    assert.equal(inferImportFormat("cases"), null)
  })

  void test("samples are valid json and jsonl with unique ids and references", () => {
    const json = JSON.parse(sampleFor("json"))
    const lines = sampleFor("jsonl")
      .split("\n")
      .map((line) => JSON.parse(line))

    assert.ok(json.dataset.name)
    assert.equal(json.cases.length, lines.length)
    assert.equal(new Set(lines.map((sampleCase) => sampleCase.id)).size, lines.length)

    for (const sampleCase of lines) {
      assert.notEqual(sampleCase.source_language, sampleCase.target_language)
      assert.ok(sampleCase.references.length > 0)
    }
  })
})
