import type { TeamAiModelData, TeamAiModelListData } from "../../../types/generated"

/** Stands for "no choice": the select shows nothing for null or "". No model name holds a colon. */
const DEFAULT_MODEL = "curlydots:default"

interface ModelOption {
  id: string
  label: string
}

const POLLING = { interval: 1000, attempts: 60 }

/**
 * Asks until a worker has the provider's answer. Throws when the lookup failed or
 * takes too long.
 */
const awaitModels = async (
  fetchList: () => Promise<TeamAiModelListData>,
  signal: AbortSignal,
  { interval, attempts } = POLLING,
): Promise<TeamAiModelData[]> => {
  const list = await fetchList()
  if (list.status === "ready") {
    return list.models
  }
  if (list.status !== "pending" || attempts <= 1) {
    throw new Error("The model list could not be loaded.")
  }
  // oxlint-disable-next-line promise/avoid-new -- Browser timers do not return promises.
  await new Promise<void>((resolve) => setTimeout(resolve, interval))
  signal.throwIfAborted()
  return awaitModels(fetchList, signal, { interval, attempts: attempts - 1 })
}

/**
 * The default first, then the provider's models. A saved model the provider no longer
 * lists stays visible, so the page never shows another model than the one in use.
 */
const modelOptions = (models: TeamAiModelData[], saved: string | null, defaultModel: string): ModelOption[] => [
  { id: DEFAULT_MODEL, label: `CurlyDots default (${defaultModel})` },
  ...(saved !== null && !models.some((model) => model.id === saved) ? [{ id: saved, label: saved }] : []),
  ...models.map(({ id, label }) => ({ id, label })),
]

export type { ModelOption }
export { awaitModels, DEFAULT_MODEL, modelOptions }
