import type { UsageMetrics } from "../types"

type RangePreset = "7d" | "30d" | "90d" | "month" | "last-month"

const MICROS_PER_USD = 1_000_000

/**
 * Single requests often cost fractions of a cent, so amounts below one cent keep four decimals.
 */
const formatUsd = (micros: number): string => {
    const usd = micros / MICROS_PER_USD
    const digits = usd !== 0 && Math.abs(usd) < 0.01 ? 4 : 2
    return new Intl.NumberFormat("en-US", {
        style: "currency",
        currency: "USD",
        minimumFractionDigits: digits,
        maximumFractionDigits: digits,
    }).format(usd)
}

const formatCount = (value: number): string => new Intl.NumberFormat("en-US").format(value)

const formatTokens = (tokens: number): string =>
    new Intl.NumberFormat("en-US", {
        notation: "compact",
        maximumFractionDigits: 1,
    }).format(tokens)

/**
 * Returns null instead of a ratio when there is nothing to divide by, so the UI shows a dash, not 0%.
 */
const ratio = (part: number, whole: number): number | null => (whole === 0 ? null : part / whole)

const formatShare = (value: number | null): string => (value === null ? "—" : `${(value * 100).toFixed(1)}%`)

/**
 * Share of hosted spend (at list price) that ran through the batch API. The batch
 * discount is where the margin comes from, so this weighs by price, not request count.
 */
const batchShare = (metrics: UsageMetrics): number | null =>
    ratio(metrics.batch_list_price_usd_micros, metrics.list_price_usd_micros)

const formatAxisUsd = (value: number): string =>
    new Intl.NumberFormat("en-US", {
        style: "currency",
        currency: "USD",
        maximumFractionDigits: Math.abs(value) < 10 ? 2 : 0,
    }).format(Math.abs(value) < 0.005 ? 0 : value)

const marginRate = (metrics: UsageMetrics): number | null => ratio(metrics.margin_usd_micros, metrics.billed_usd_micros)

const failureRate = (metrics: UsageMetrics): number | null => ratio(metrics.failed_requests, metrics.requests)

const toIsoDate = (date: Date): string =>
    `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`

const fromIsoDate = (value: string): Date => {
    const [year, month, day] = value.split("-").map(Number)
    return new Date(year ?? 1970, (month ?? 1) - 1, day ?? 1)
}

/**
 * Day ranges end today and include it, so "7d" covers today and the six days before.
 */
const presetRange = (preset: RangePreset, today: Date): [Date, Date] => {
    const year = today.getFullYear()
    const month = today.getMonth()
    const day = today.getDate()
    const ranges: Record<RangePreset, [Date, Date]> = {
        "7d": [new Date(year, month, day - 6), new Date(year, month, day)],
        "30d": [new Date(year, month, day - 29), new Date(year, month, day)],
        "90d": [new Date(year, month, day - 89), new Date(year, month, day)],
        month: [new Date(year, month, 1), new Date(year, month, day)],
        "last-month": [new Date(year, month - 1, 1), new Date(year, month, 0)],
    }
    return ranges[preset]
}

export type { RangePreset }
export {
    formatAxisUsd,
    batchShare,
    failureRate,
    formatCount,
    formatShare,
    formatTokens,
    formatUsd,
    fromIsoDate,
    marginRate,
    presetRange,
    ratio,
    toIsoDate,
}
