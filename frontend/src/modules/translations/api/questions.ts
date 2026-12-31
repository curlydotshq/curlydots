import api from "../../../api"
import type { TranslationQuestionData } from "../../../types/generated"
import type { PaginationMeta } from "../types"

type QuestionStatus = "open" | "answered" | "dismissed"

interface QuestionAnswer {
  answer: string
  key_ids: string[]
  excluded_key_ids: string[]
}

interface QuestionsResponse {
  data: TranslationQuestionData[]
  meta: PaginationMeta
}

const questionsUrl = (teamSlug: string, projectSlug: string): string =>
  `api/teams/${teamSlug}/projects/${projectSlug}/questions`

/** Every question query of a project starts with this key, so one invalidation refreshes list and count. */
const questionsKey = (teamSlug: string, projectSlug: string): string[] => ["translationQuestions", teamSlug, projectSlug]

const fetchQuestions = async (
  teamSlug: string,
  projectSlug: string,
  filter: { status: QuestionStatus; page: number },
): Promise<QuestionsResponse> =>
  api.get(questionsUrl(teamSlug, projectSlug), { searchParams: filter }).json<QuestionsResponse>()

const fetchOpenQuestionCount = async (teamSlug: string, projectSlug: string): Promise<number> => {
  const { data } = await api.get(`${questionsUrl(teamSlug, projectSlug)}/count`).json<{ data: { open: number } }>()
  return data.open
}

const answerQuestion = async (
  teamSlug: string,
  projectSlug: string,
  { questionId, ...answer }: QuestionAnswer & { questionId: string },
): Promise<TranslationQuestionData> => {
  const { data } = await api
    .post(`${questionsUrl(teamSlug, projectSlug)}/${questionId}/answer`, { json: answer })
    .json<{ data: TranslationQuestionData }>()
  return data
}

const dismissQuestion = async (teamSlug: string, projectSlug: string, questionId: string): Promise<void> => {
  await api.post(`${questionsUrl(teamSlug, projectSlug)}/${questionId}/dismiss`)
}

/** Takes back an answer or a dismissal. Returns the question open again; an answered one gets a new ID. */
const reopenQuestion = async (
  teamSlug: string,
  projectSlug: string,
  questionId: string,
): Promise<TranslationQuestionData> => {
  const { data } = await api
    .post(`${questionsUrl(teamSlug, projectSlug)}/${questionId}/undo`)
    .json<{ data: TranslationQuestionData }>()
  return data
}

export type { QuestionAnswer, QuestionsResponse, QuestionStatus }
export { answerQuestion, dismissQuestion, fetchOpenQuestionCount, fetchQuestions, questionsKey, reopenQuestion }
