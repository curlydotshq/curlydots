type QaSeverity = "error" | "warning"

const qaCountLabel = (count: number, severity: QaSeverity): string =>
  `${count.toLocaleString("en-US")} ${count === 1 ? severity : `${severity}s`}`

const qaSeverity = (value: unknown): QaSeverity | undefined =>
  value === "error" || value === "warning" ? value : undefined

export type { QaSeverity }
export { qaCountLabel, qaSeverity }
