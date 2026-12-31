import type { BillingPaymentMethodData } from "../../../types/generated"
import type { Locale } from "./locale.ts"

const capitalize = (text: string): string => text.charAt(0).toUpperCase() + text.slice(1).replaceAll("_", " ")

/**
 * The payment method as Stripe reports it, such as "Visa •••• 4242, expires 02/2027".
 */
const paymentMethodLabel = (method: BillingPaymentMethodData | null): string | null => {
  if (!method) {
    return null
  }
  if (!method.last4) {
    return capitalize(method.type)
  }
  const expiry = method.exp_month && method.exp_year ? `, expires ${String(method.exp_month).padStart(2, "0")}/${method.exp_year}` : ""
  return `${capitalize(method.brand ?? method.type)} •••• ${method.last4}${expiry}`
}

const countryName = (code: string | null, locale: Locale = "en"): string | null =>
  code ? (new Intl.DisplayNames([locale], { type: "region" }).of(code) ?? code) : null

export { paymentMethodLabel, countryName }
