import type { BillingOverviewData } from "../../../types/generated"
import { formatUsdMicros } from "./money.ts"
import { hasHadCredit } from "./starterCredit.ts"

type GlobalAlertBilling = Pick<
  BillingOverviewData,
  | "ai_paused"
  | "ai_paused_reason"
  | "can_manage"
  | "credit_balance_usd_micros"
  | "credit_low"
  | "credit_transactions"
  | "payment_failed"
  | "payment_failed_downgrade_at"
  | "subscription_status"
>

type GlobalAlertKey =
  | "payment_failed_canceled"
  | "payment_failed"
  | "key_rejected"
  | "plan_required"
  | "spend_paused"
  | "insufficient_credit"
  | "ai_paused"
  | "credit_low"

type GlobalAlertSeverity = "error" | "warn"

interface GlobalAlertAction {
  label: string
  to: {
    name: "team-billing" | "team-settings"
    params: {
      teamSlug: string
    }
    query?: {
      section: "ai-key"
    }
  }
}

interface GlobalAlert {
  key: GlobalAlertKey
  severity: GlobalAlertSeverity
  icon: string
  message: string
  actions: GlobalAlertAction[]
}

interface GlobalAlertContext {
  billing: GlobalAlertBilling | undefined
  teamSlug: string | undefined
  routeName: string | symbol | null | undefined
  /** The section of Team Settings that is open, if any. */
  section?: unknown
}

interface TeamBillingStatusQueryContext {
  billingEnabled: boolean | undefined
  routeName: string | symbol | null | undefined
  teamSlug: string | undefined
  currentTeamSlug: string | undefined
}

const formatDowngradeDate = (value: string | null): string | null => {
  if (!value) {
    return null
  }
  const parsed = new Date(value)
  return Number.isNaN(parsed.getTime()) ? null : parsed.toLocaleDateString()
}

/**
 * Whether the global banner should subscribe to the team's billing query.
 * Skips non-team pages, unknown/unmatched team slugs, and the billing page itself
 * (which already owns its own live billing query and full page messages).
 */
const shouldFetchTeamBillingStatus = ({
  billingEnabled,
  routeName,
  teamSlug,
  currentTeamSlug,
}: TeamBillingStatusQueryContext): boolean =>
  billingEnabled === true &&
  typeof teamSlug === "string" &&
  teamSlug !== "" &&
  teamSlug === currentTeamSlug &&
  routeName !== "team-billing"

/**
 * Picks the single highest-priority team status banner to display globally across
 * team-scoped pages, or null when no global banner applies.
 */
const resolveGlobalAlert = ({ billing, teamSlug, routeName, section }: GlobalAlertContext): GlobalAlert | null => {
  if (!billing || !teamSlug || routeName === "team-billing") {
    return null
  }

  const billingRoute = { name: "team-billing" as const, params: { teamSlug } }
  const aiKeyRoute = {
    name: "team-settings" as const,
    params: { teamSlug },
    query: { section: "ai-key" as const },
  }
  const isAiKeyOpen = routeName === "team-settings" && section === "ai-key"

  if (billing.payment_failed && billing.subscription_status === "canceled") {
    const downgradeDate = formatDowngradeDate(billing.payment_failed_downgrade_at)
    const downgradeClause = downgradeDate
      ? ` Your team moves to Free on ${downgradeDate} unless ${billing.can_manage ? "you restart" : "the team owner restarts"} Cloud.`
      : ""
    return {
      key: "payment_failed_canceled",
      severity: "error",
      icon: "pi-exclamation-circle",
      message: billing.can_manage
        ? `Your subscription ended after a failed payment, so AI translation is paused.${downgradeClause}`
        : `Your team's subscription ended after a failed payment, so AI translation is paused.${downgradeClause}${downgradeDate ? "" : " Ask the team owner to restart Cloud."}`,
      actions: billing.can_manage ? [{ label: "Restart Cloud", to: billingRoute }] : [],
    }
  }

  if (billing.payment_failed) {
    const downgradeDate = formatDowngradeDate(billing.payment_failed_downgrade_at)
    const downgradeClause = downgradeDate ? ` If it stays unpaid on ${downgradeDate}, the team moves to Free.` : ""
    return {
      key: "payment_failed",
      severity: "error",
      icon: "pi-exclamation-circle",
      message: billing.can_manage
        ? `The last Cloud plan payment failed, so AI translation is paused.${downgradeClause}`
        : `The last Cloud plan payment failed, so AI translation is paused.${downgradeClause} Ask the team owner to update the payment method.`,
      actions: billing.can_manage ? [{ label: "Update payment method", to: billingRoute }] : [],
    }
  }

  if (billing.ai_paused_reason === "key_rejected") {
    if (isAiKeyOpen) {
      return null
    }
    return {
      key: "key_rejected",
      severity: "error",
      icon: "pi-exclamation-circle",
      message: billing.can_manage
        ? "The AI provider rejected your team's own key, so new AI translations are paused."
        : "The AI provider rejected your team's own key, so new AI translations are paused. Ask the team owner to replace or remove it.",
      actions: billing.can_manage ? [{ label: "Replace or remove key", to: aiKeyRoute }] : [],
    }
  }

  if (billing.ai_paused_reason === "plan_required") {
    if (isAiKeyOpen) {
      return null
    }
    return {
      key: "plan_required",
      severity: "warn",
      icon: "pi-exclamation-triangle",
      message: billing.can_manage
        ? "Your team's own AI key needs the Cloud plan, so new AI translations are paused."
        : "Your team's own AI key needs the Cloud plan, so new AI translations are paused. Ask the team owner to switch to Cloud or remove the key.",
      actions: billing.can_manage
        ? [
            { label: "Switch to Cloud", to: billingRoute },
            { label: "Remove key", to: aiKeyRoute },
          ]
        : [],
    }
  }

  if (billing.ai_paused_reason === "spend_paused") {
    return {
      key: "spend_paused",
      severity: "warn",
      icon: "pi-pause-circle",
      message: "New AI translations are temporarily paused on our side. Your published translations keep being served.",
      actions: [],
    }
  }

  if (billing.ai_paused) {
    if (billing.ai_paused_reason === "insufficient_credit" && !hasHadCredit(billing)) {
      return null
    }
    if (billing.ai_paused_reason === "insufficient_credit") {
      return {
        key: "insufficient_credit",
        severity: "warn",
        icon: "pi-pause-circle",
        message: billing.can_manage
          ? "AI credit is used up, so new AI translations are paused."
          : "AI credit is used up, so new AI translations are paused. Ask the team owner to add credit.",
        actions: billing.can_manage ? [{ label: "Add credit", to: billingRoute }] : [],
      }
    }
    return {
      key: "ai_paused",
      severity: "warn",
      icon: "pi-pause-circle",
      message: billing.can_manage
        ? "New AI translations are paused. Your published translations keep being served."
        : "New AI translations are paused. Ask the team owner to check billing.",
      actions: billing.can_manage ? [{ label: "Open billing", to: billingRoute }] : [],
    }
  }

  if (billing.credit_low && billing.can_manage) {
    return {
      key: "credit_low",
      severity: "warn",
      icon: "pi-exclamation-triangle",
      message: `Only ${formatUsdMicros(billing.credit_balance_usd_micros)} of AI credit is left. New AI translations pause when it is used up.`,
      actions: [{ label: "Add credit", to: billingRoute }],
    }
  }

  return null
}

export type {
  GlobalAlert,
  GlobalAlertAction,
  GlobalAlertBilling,
  GlobalAlertContext,
  GlobalAlertKey,
  GlobalAlertSeverity,
  TeamBillingStatusQueryContext,
}
export { resolveGlobalAlert, shouldFetchTeamBillingStatus }
