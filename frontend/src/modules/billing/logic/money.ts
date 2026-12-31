const MICROS_PER_UNIT = 1_000_000

/**
 * Formats a dollar amount kept in micros ($1 = 1,000,000), such as the AI credit
 * balance or one request's charge, with sub-cent precision.
 */
const formatUsdMicros = (micros: number, intl = "en-US"): string => {
  const amount = micros / MICROS_PER_UNIT
  const small = micros !== 0 && Math.abs(amount) < 0.01
  return new Intl.NumberFormat(intl, {
    style: "currency",
    currency: "USD",
    minimumFractionDigits: 2,
    maximumFractionDigits: small ? 6 : 2,
  }).format(amount)
}

/** Currencies Stripe counts in whole units instead of cents, as in LocalPrices.php. */
const zeroDecimal = new Set(["jpy", "krw"])

/**
 * Formats an amount in a currency's smallest unit as Stripe counts it: 1000 is $10 but ¥1,000.
 */
const formatCents = (cents: number, currency: string, intl = "en-US"): string =>
{
  const units = zeroDecimal.has(currency.toLowerCase()) ? 1 : 100
  const digits = cents % units === 0 ? 0 : 2
  return new Intl.NumberFormat(intl, {
    style: "currency",
    currency: currency.toUpperCase(),
    minimumFractionDigits: digits,
    maximumFractionDigits: digits,
  }).format(cents / units)
}

/**
 * What the customer pays per month on the yearly price, and how many months that saves.
 */
const yearlySavings = (monthlyCents: number, yearlyCents: number): { perMonthCents: number; freeMonths: number } => ({
  perMonthCents: Math.round(yearlyCents / 12),
  freeMonths: monthlyCents > 0 ? Math.round(12 - yearlyCents / monthlyCents) : 0,
})

export { formatUsdMicros, formatCents, yearlySavings }
