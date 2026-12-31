import { qaCountLabel } from "../../translations/logic/qa.ts"
import type { QaSeverity } from "../../translations/logic/qa.ts"
import type { DashboardProjectStatus } from "../types"

const pollInterval = (projects: DashboardProjectStatus[]): number | false => {
  if (projects.some((project) => project.is_translating || project.is_starting)) {
    return 5000
  }
  return projects.some((project) => project.missing_translations > 0) ? 30_000 : false
}

const summary = (projects: DashboardProjectStatus[]): string => {
  const active = projects.filter((project) => project.is_translating || project.is_starting).length
  const attention = projects.filter(
    (project) => project.needs_setup_issues.length > 0 || project.qa_errors > 0 || (!project.is_translating && !project.is_starting && project.missing_translations > 0),
  ).length
  const counts = []
  if (active) {
    counts.push(`${active} translating`)
  }
  if (attention) {
    counts.push(`${attention} ${attention === 1 ? "needs" : "need"} attention`)
  }
  return `${projects.length} ${projects.length === 1 ? "project" : "projects"} · ${counts.join(", ") || "All caught up"}`
}

const projectRoute = (project: DashboardProjectStatus, page: "settings" | "translations") => ({
  name: `project-${page}`,
  params: {
    teamSlug: project.team_slug,
    projectSlug: project.project_slug,
  },
})

/** Links to the translations with unresolved errors and warnings, for those a project has. */
const qaLinks = (project: DashboardProjectStatus) => {
  const counts: [QaSeverity, number][] = [["error", project.qa_errors], ["warning", project.qa_warnings]]
  return counts.filter(([, count]) => count > 0).map(([severity, count]) => ({
    severity,
    label: qaCountLabel(count, severity),
    to: { ...projectRoute(project, "translations"), query: { qa: severity } },
  }))
}

const blockedTranslationMessage = (reason: string | null): string | null => {
  if (reason === null) {
    return null
  }
  if (reason === "model_not_priced") {
    return "AI translation is paused: the AI model is not yet available for billing. We have been notified and are fixing it."
  }
  if (reason === "insufficient_credit") {
    return "Paused: no AI credit"
  }
  if (reason === "waiting_for_running") {
    return "The rest starts when the running translations finish."
  }
  if (reason === "key_rejected") {
    return "AI translation is paused: the AI provider rejected your team's own key."
  }
  if (reason === "plan_required") {
    return "AI translation is paused: your team's own AI key needs the Cloud plan."
  }
  if (reason === "payment_failed") {
    return "AI translation is paused: your team's last plan payment failed. Update the payment method in the billing settings to continue."
  }
  if (reason === "spend_paused") {
    return "AI translation is paused on our side for now. Your credit is not affected; start the translation again later."
  }
  return "AI translation did not start for this team."
}

export { blockedTranslationMessage, pollInterval, projectRoute, qaLinks, summary }
