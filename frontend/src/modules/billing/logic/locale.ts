/**
 * The language of the order review, the withdrawal and cancellation forms and their
 * receipts. The rest of the app is English; these legal steps follow the customer:
 * a `?lang=` link (the emails add one), else the browser's language.
 */
type Locale = "en" | "de"

const locales: readonly Locale[] = ["en", "de"]

const pickLocale = (query: unknown, browserLanguages: readonly string[] = []): Locale => {
  if (query === "de" || query === "en") {
    return query
  }
  const browser = browserLanguages.find((language) => locales.some((locale) => language.toLowerCase().startsWith(locale)))
  return browser?.toLowerCase().startsWith("de") ? "de" : "en"
}

const browserLanguages = (): readonly string[] => (typeof navigator === "undefined" ? [] : navigator.languages)

/**
 * The BCP 47 tag for number and date formatting.
 */
const intlLocale = (locale: Locale): string => (locale === "de" ? "de-DE" : "en-US")

const formatDate = (iso: string, locale: Locale): string =>
  new Date(iso).toLocaleDateString(intlLocale(locale), { day: "numeric", month: "long", year: "numeric" })

const formatDateTime = (iso: string, locale: Locale): string =>
  new Date(iso).toLocaleString(intlLocale(locale), { dateStyle: "long", timeStyle: "medium" })

export type { Locale }
export { locales, pickLocale, browserLanguages, intlLocale, formatDate, formatDateTime }
