import type { BillingTaxRateData } from "../../../types/generated"
import { countryName } from "./invoiceDetails.ts"
import { intlLocale } from "./locale.ts"
import type { Locale } from "./locale.ts"

/** ISO 3166 countries and territories a buyer can live in, without those Stripe cannot serve. */
const countryCodes =
  "AD AE AF AG AI AL AM AO AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BW BY BZ CA CC CD CF CG CH CI CK CL CM CO CR CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GT GU GW GY HK HN HR HT HU ID IE IL IM IN IO IQ IS IT JE JM JO JP KE KG KH KI KM KN KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SZ TC TD TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW".split(
    " ",
  )

const countryOptions = (): { code: string; name: string }[] =>
  countryCodes
    .map((code) => ({ code, name: countryName(code) ?? code }))
    .sort((left, right) => left.name.localeCompare(right.name, "en"))

/**
 * The country of the browser's time zone, or Germany where the browser cannot tell.
 */
const guessCountry = (timeZone: string = new Intl.DateTimeFormat().resolvedOptions().timeZone): string =>
  countryCodes.find((code) => {
    // Older engines have the time zones as a property
    const region = new Intl.Locale(`und-${code}`) as Intl.Locale & { getTimeZones?: () => string[] | undefined; timeZones?: string[] }
    return (region.getTimeZones?.() ?? region.timeZones)?.includes(timeZone)
  }) ?? "DE"

/**
 * What a consumer pays with their country's tax; without a known rate, the price before tax.
 */
const grossCents = (netCents: number, tax: BillingTaxRateData): number =>
  netCents + Math.round((netCents * (tax.percent ?? 0)) / 100)

const taxNote = ({ country, percent }: BillingTaxRateData, locale: Locale = "en"): string => {
  const de = locale === "de"
  const name = countryName(country, locale)
  if (percent === null) {
    return de ? "zzgl. lokaler Steuern" : "plus local tax"
  }
  if (percent === 0) {
    return de ? `ohne USt. (${name})` : `no tax (${name})`
  }
  const rate = (percent / 100).toLocaleString(intlLocale(locale), { style: "percent", maximumFractionDigits: 3 })
  return de ? `inkl. ${rate} USt. (${name})` : `incl. ${rate} tax (${name})`
}

export { countryOptions, guessCountry, grossCents, taxNote }
