import type { BillingOverviewData, StarterCreditStatusData } from "../../../types/generated"
import { formatUsdMicros } from "./money.ts"

type StarterCredit = StarterCreditStatusData | undefined

/** Whether the team gets the starter credit as soon as the signed-in user confirms their email address. */
const awaitsStarterCredit = (teamSlug: string, starterCredit: StarterCredit): boolean =>
  starterCredit?.available === true && starterCredit.team_slug === teamSlug

/** Whether the team ever had AI credit, free or bought. Without any, an empty balance is not used up. */
const hasHadCredit = (billing: Pick<BillingOverviewData, "credit_transactions">): boolean => billing.credit_transactions.length > 0

/** What a team that never had AI credit is told, or null when its credit is used up. */
const missingCreditMessage = (
  billing: Pick<BillingOverviewData, "credit_transactions">,
  teamSlug: string,
  starterCredit: StarterCredit,
): string | null => {
  if (starterCredit && awaitsStarterCredit(teamSlug, starterCredit)) {
    return `Your free ${formatUsdMicros(starterCredit.amount_usd_micros)} of AI credit has not arrived yet. Confirm your email address to get it and start AI translation.`
  }
  return hasHadCredit(billing) ? null : "This team has no AI credit yet, so AI translation is paused."
}

export { awaitsStarterCredit, hasHadCredit, missingCreditMessage }
