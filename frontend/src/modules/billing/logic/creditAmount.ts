import type { BillingOverviewData } from "../../../types/generated"
import { formatCents } from "./money.ts"

/**
 * Reads an amount typed with a dot or comma as exact cents, without going through
 * a decimal number. Thousands separators are refused: "1,000" could mean $1 or $1,000.
 */
const parseCents = (input: string): number | null => {
  const match = /^(?<units>\d+)(?:[.,](?<cents>\d{0,2}))?$/u.exec(input.trim())
  if (!match?.groups) {
    return null
  }
  return Number(match.groups.units) * 100 + Number((match.groups.cents ?? "").padEnd(2, "0"))
}

/**
 * The typed credit amount as net cents, or what the buyer has to correct.
 */
const checkCreditAmount = (
  billing: BillingOverviewData,
  input: string,
): { netCents: number; error: null } | { netCents: null; error: string } => {
  const netCents = parseCents(input)
  if (netCents === null) {
    return { netCents: null, error: "Enter dollars with up to two decimals and no thousands separator." }
  }
  if (netCents < billing.credit_min_cents || netCents > billing.credit_max_cents) {
    const min = formatCents(billing.credit_min_cents, "usd")
    const max = formatCents(billing.credit_max_cents, "usd")
    return { netCents: null, error: `Enter an amount from ${min} to ${max}.` }
  }
  return { netCents, error: null }
}

/**
 * What a dollar amount of credit costs before tax in the buyer's currency, as in LocalPrices.php.
 */
const creditPriceCents = (billing: BillingOverviewData, netCents: number): number =>
  Math.round((netCents * billing.credit_price_cents_per_10000_usd) / 1_000_000)

export { parseCents, checkCreditAmount, creditPriceCents }
