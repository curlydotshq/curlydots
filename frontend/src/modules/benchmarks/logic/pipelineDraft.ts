import type { BenchmarkPipeline, PipelinePreset, PipelineStage } from "../types"

interface PipelineDraft {
  id: string | null
  name: string
  description: string
  stages: PipelineStage[]
}

const MODEL_ID_PATTERN = /^[A-Za-z0-9][A-Za-z0-9._:/@+-]*$/

const cloneStage = (stage: PipelineStage): PipelineStage => ({
  role: stage.role,
  provider: stage.provider,
  model: stage.model,
  instructions: stage.instructions,
  input_price_per_million: stage.input_price_per_million,
  output_price_per_million: stage.output_price_per_million,
})

const cloneStages = (stages: PipelineStage[]): PipelineStage[] => stages.map((stage) => cloneStage(stage))

const cloneDraft = (draft: PipelineDraft): PipelineDraft => ({
  id: draft.id,
  name: draft.name,
  description: draft.description,
  stages: cloneStages(draft.stages),
})

const stagesForSave = (stages: PipelineStage[]): PipelineStage[] =>
  stages.map((stage) => ({
    role: stage.role,
    provider: stage.provider,
    model: stage.model.trim(),
    instructions: stage.instructions !== null && stage.instructions.trim() !== "" ? stage.instructions : null,
    input_price_per_million: stage.input_price_per_million,
    output_price_per_million: stage.output_price_per_million,
  }))

const stageRoleForIndex = (index: number): PipelineStage["role"] => (index === 0 ? "translate" : "review")

const emptyStage = (role: PipelineStage["role"], provider: string, model: string): PipelineStage => ({
  role,
  provider,
  model,
  instructions: null,
  input_price_per_million: null,
  output_price_per_million: null,
})

const draftFromPreset = (preset: PipelinePreset): PipelineDraft => ({
  id: null,
  name: preset.name,
  description: preset.description,
  stages: cloneStages(preset.stages),
})

const draftForEdit = (pipeline: BenchmarkPipeline): PipelineDraft => ({
  id: pipeline.id,
  name: pipeline.name,
  description: pipeline.description ?? "",
  stages: cloneStages(pipeline.stages),
})

const draftForDuplicate = (pipeline: BenchmarkPipeline): PipelineDraft => ({
  ...draftForEdit(pipeline),
  id: null,
  name: `${pipeline.name} (copy)`.slice(0, 120),
})

/**
 * Mirrors the server rules so the editor can show problems before submitting.
 */
const validatePipelineDraft = (draft: PipelineDraft, allowedProviders: string[], maxStages: number): string[] => {
  const problems: string[] = []

  if (draft.name.trim() === "") {
    problems.push("Name is required.")
  }

  if (draft.stages.length === 0 || draft.stages.length > maxStages) {
    problems.push(`A pipeline needs between 1 and ${maxStages} stages.`)
  }

  for (const [index, stage] of draft.stages.entries()) {
    const label = `Stage ${index + 1}`
    const expectedRole = stageRoleForIndex(index)

    if (stage.role !== expectedRole) {
      problems.push(`${label} must ${expectedRole === "translate" ? "translate" : "review the previous draft"}.`)
    }

    if (!allowedProviders.includes(stage.provider)) {
      problems.push(`${label}: choose a supported provider.`)
    }

    if (!MODEL_ID_PATTERN.test(stage.model.trim())) {
      problems.push(`${label}: enter a valid model id.`)
    }

    for (const price of [stage.input_price_per_million, stage.output_price_per_million]) {
      if (price !== null && price < 0) {
        problems.push(`${label}: prices cannot be negative.`)
      }
    }
  }

  return problems
}

const hasUnknownRates = (stages: PipelineStage[]): boolean =>
  stages.some((stage) => stage.input_price_per_million === null || stage.output_price_per_million === null)

export type { PipelineDraft }
export {
  cloneDraft,
  cloneStage,
  draftForDuplicate,
  draftForEdit,
  draftFromPreset,
  emptyStage,
  hasUnknownRates,
  stageRoleForIndex,
  stagesForSave,
  validatePipelineDraft,
}
