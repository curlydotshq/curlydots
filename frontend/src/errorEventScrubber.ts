const rules: [RegExp, string][] = [
  // Reset, invitation and verification links carry their token in the query string
  [/[?#][^\s"'<>?#]*=[^\s"'<>]*/gu, ""],
  [/(?<![A-Za-z0-9])sk-[\w-]{16,}/gu, "[redacted]"],
  [/(?<![A-Za-z0-9])AIza[\w-]{20,}/gu, "[redacted]"],
]

const scrubText = (text: string): string =>
  rules.reduce((result, [pattern, replacement]) => result.replace(pattern, replacement), text)

/**
 * Remove query strings and provider keys from every text in an error report.
 */
const scrub = <Value>(value: Value): Value => {
  if (typeof value === "string") {
    return scrubText(value) as Value
  }
  if (Array.isArray(value)) {
    return value.map((item: unknown) => scrub(item)) as Value
  }
  if (value !== null && typeof value === "object" && Object.getPrototypeOf(value) === Object.prototype) {
    return Object.fromEntries(Object.entries(value).map(([key, item]) => [key, scrub(item as unknown)])) as Value
  }
  return value
}

export default scrub
