import type {
  BillingCancellationPreviewData,
  BillingContractData,
  BillingOverviewData,
  BillingTaxRateData,
  ContractDeclarationReceiptData,
} from "../../../types/generated"
import { creditPriceCents } from "./creditAmount.ts"
import { formatDate, intlLocale } from "./locale.ts"
import type { Locale } from "./locale.ts"
import { formatCents, formatUsdMicros } from "./money.ts"
import { grossCents, taxNote } from "./tax.ts"

type CheckoutResult = "plan" | "credit" | "cancelled"

interface CheckoutNotice {
  severity: "success" | "secondary"
  text: string
}

const checkoutResult = (value: unknown): CheckoutResult | null =>
  value === "plan" || value === "credit" || value === "cancelled" ? value : null

type PurchaseProgress = "waiting" | "done" | null

/**
 * Where the purchase stands that Stripe sent the customer back from. Stripe confirms
 * payments by webhook, so the contract can take a few seconds to arrive, and a plan's
 * subscription can follow after it. Null when there is nothing (more) to tell.
 */
const purchaseProgress = (
  result: CheckoutResult | null,
  order: unknown,
  billing: Pick<BillingOverviewData, "contracts" | "plan" | "payment_failed">,
): PurchaseProgress => {
  if ((result !== "plan" && result !== "credit") || typeof order !== "string") {
    return null
  }
  const contract = billing.contracts.find(({ number }) => number === order)
  if (!contract) {
    return "waiting"
  }
  if (contract.withdrawn_at || (contract.ends_at && new Date(contract.ends_at) <= new Date())) {
    return null
  }
  return result === "credit" || (billing.plan === "cloud" && !billing.payment_failed) ? "done" : "waiting"
}

/** The message shown after Stripe sends the customer back. */
const checkoutNotice = (
  result: CheckoutResult | null,
  order: unknown,
  billing: Pick<BillingOverviewData, "contracts" | "plan" | "payment_failed">,
): CheckoutNotice | null => {
  if (result === "cancelled") {
    return { severity: "secondary", text: "Checkout was cancelled. Nothing was charged." }
  }
  const progress = purchaseProgress(result, order, billing)
  if (progress === null) {
    return null
  }
  if (progress === "waiting") {
    const action = result === "plan" ? "activating your Cloud plan" : "adding your AI credit"
    return { severity: "secondary", text: `Thanks for your order! We are ${action}. This usually takes a few seconds.` }
  }
  const cents = billing.contracts.find(({ number }) => number === order)?.credit_usd_cents ?? 0
  return { severity: "success", text: result === "plan" ? "Thanks! Your Cloud plan is active." : `Thanks! ${formatUsdMicros(cents * 10_000)} of AI credit was added.` }
}

/**
 * What the owner is asked before cancelling the plan. The preview is null when the end
 * could not be loaded. Consumers get more back by withdrawing while they still can.
 */
const cancellationQuestion = (preview: BillingCancellationPreviewData | null, planContract?: BillingContractData): string => {
  if (!preview) {
    return "Cancel the Cloud plan? We could not load its end date right now. We email it to you after you cancel."
  }
  const date = new Date(preview.ends_at).toLocaleDateString()
  return preview.refund_cents > 0
    ? `Cancel the Cloud plan? It ends on ${date}, and we refund ${formatCents(preview.refund_cents, preview.currency)} for the time after that. This cannot be undone.`
    : `Cancel the Cloud plan? You keep it until ${date}, the end of the time you paid for. Your team then moves to Free. ${refundNote(planContract)}`
}

const keyUsageSeverity = (used: number, limit: number | null): "ok" | "warn" | "full" => {
  if (limit === null || used < limit * 0.8) {
    return "ok"
  }
  return used >= limit ? "full" : "warn"
}

/** The Cloud plan's price before tax. */
const planNetCents = (billing: BillingOverviewData, interval: "monthly" | "yearly"): number =>
  interval === "yearly" ? billing.cloud_yearly_price_cents : billing.cloud_monthly_price_cents

/**
 * While the price catalog is unavailable, the API sends zero prices and limits. Nothing
 * can be bought then, but an existing plan can still be cancelled.
 */
const catalogAvailable = (billing: BillingOverviewData): boolean =>
  [
    billing.cloud_monthly_price_cents,
    billing.cloud_yearly_price_cents,
    billing.credit_min_cents,
    billing.credit_max_cents,
  ].every((cents) => cents > 0)

const subscriptionTerms = (interval: "monthly" | "yearly", locale: Locale = "en"): string => {
  if (locale === "de") {
    return interval === "yearly"
      ? "Jährlich im Voraus. Kündbar zum Ende des ersten Jahres, danach unbefristet mit einem Monat Kündigungsfrist und anteiliger Erstattung."
      : "Monatlich im Voraus, unbefristet. Jederzeit zum Ende des Abrechnungsmonats kündbar."
  }
  return interval === "yearly"
    ? "Billed yearly in advance. Cancel at the end of year one. After that, the plan continues until cancelled with one month’s notice and a pro rata refund."
    : "Billed monthly in advance until cancelled. Cancel anytime, effective at the end of your billing month."
}

type Order = { kind: "plan"; interval: "monthly" | "yearly" } | { kind: "credit"; netCents: number }

type OrderRequest = ({ interval: "monthly" | "yearly" } | { net_cents: number }) & { expected_price_cents: number; currency: string }

/**
 * What the checkout request says about the order, with the price before tax the buyer
 * reviewed, so the API can reject one that changed since.
 */
const orderRequest = (billing: BillingOverviewData, order: Order): OrderRequest =>
  order.kind === "plan"
    ? { interval: order.interval, expected_price_cents: planNetCents(billing, order.interval), currency: billing.currency }
    : { net_cents: order.netCents, expected_price_cents: creditPriceCents(billing, order.netCents), currency: billing.credit_currency }

interface OrderOptions {
  isBusiness: boolean
  tax: BillingTaxRateData
  locale: Locale
}

interface OrderSummary {
  product: string
  rows: { label: string; value: string; usageUrl?: string }[]
}

const priceText = (
  price: { netCents: number; period: string },
  currency: string,
  { isBusiness, locale, tax }: OrderOptions,
): string => {
  const amount = formatCents(isBusiness ? price.netCents : grossCents(price.netCents, tax), currency, intlLocale(locale))
  const de = locale === "de"
  const businessTax = de ? "zzgl. ggf. anfallender USt." : "plus applicable VAT"
  const consumerTax = `${taxNote(tax, locale)}. ${de ? "Stripe berechnet die Steuer endgültig anhand Ihrer Adresse." : "Stripe sets the final tax from your address."}`
  return `${amount} ${price.period}, ${isBusiness ? businessTax : consumerTax}`
}

/**
 * Everything the buyer must see before the order button (§ 312j (2) BGB): product and
 * features, the total including VAT, term, renewal and cancellation, and for credit
 * how usage is charged.
 */
const orderSummary = (
  billing: BillingOverviewData,
  order: Order,
  { isBusiness, locale, tax }: OrderOptions,
): OrderSummary => {
  const de = locale === "de"
  const totalLabel = de ? "Gesamtpreis" : "Total"

  if (order.kind === "plan") {
    const yearly = order.interval === "yearly"
    const period = de ? `pro ${yearly ? "Jahr" : "Monat"}` : `per ${yearly ? "year" : "month"}`
    return {
      product: "CurlyDots Cloud",
      rows: [
        { label: totalLabel, value: priceText({ netCents: planNetCents(billing, order.interval), period }, billing.currency, { isBusiness, locale, tax }) },
        { label: de ? "Enthalten" : "Includes", value: de ? "Unbegrenzte Keys, Sprachen, Projekte und Mitglieder. Eigener KI-Schlüssel oder separates Guthaben." : "Unlimited keys, languages, projects and seats. Use your own AI key or buy credit separately." },
        { label: de ? "Laufzeit" : "Subscription", value: subscriptionTerms(order.interval, locale) },
      ],
    }
  }

  const credit = formatCents(order.netCents, "usd", intlLocale(locale))
  const price = { netCents: creditPriceCents(billing, order.netCents), period: de ? "einmalig" : "once" }
  return {
    product: de ? `${credit} KI-Guthaben` : `${credit} AI credit`,
    rows: [
      { label: totalLabel, value: priceText(price, billing.credit_currency, { isBusiness, locale, tax }) },
      {
        label: de ? "Nutzung" : "Usage",
        value: de ? "Nur für KI-Übersetzungen Ihres Teams. Der Verbrauch hängt von Modell und Textmenge ab." : "For your team’s AI translations. Credit used depends on the model and amount of text.",
        usageUrl: `${de ? billing.terms_url_de : billing.terms_url}#ai-credit`,
      },
      { label: de ? "Gültigkeit" : "Validity", value: de ? "Kein Verfall während der Vertragslaufzeit. Restguthaben erstatten wir bei Vertragsende auf Wunsch." : "No expiry during your contract. Request a refund of unused credit when it ends." },
    ],
  }
}

/**
 * Where a purchased contract stands, for the list on the billing page.
 */
const contractStatus = (contract: BillingContractData, now: Date = new Date()): string => {
  const date = (iso: string) => new Date(iso).toLocaleDateString()
  if (contract.withdrawn_at) {
    return `Withdrawn on ${date(contract.withdrawn_at)}`
  }
  if (contract.ends_at) {
    return new Date(contract.ends_at) <= now ? `Ended on ${date(contract.ends_at)}` : `Ends on ${date(contract.ends_at)}`
  }
  if (contract.withdrawal_ends_at && new Date(contract.withdrawal_ends_at) > now) {
    return `Active · withdrawal possible until ${date(contract.withdrawal_ends_at)}`
  }
  return "Active"
}

const canWithdraw = (contract: BillingContractData, now: Date = new Date()): boolean =>
  !contract.withdrawn_at &&
  !(contract.ends_at && new Date(contract.ends_at) <= now) &&
  contract.withdrawal_ends_at !== null &&
  new Date(contract.withdrawal_ends_at) > now

const refundNote = (planContract?: BillingContractData): string =>
  planContract?.withdrawal_ends_at && canWithdraw(planContract)
    ? `Cancelling refunds nothing. If you want your money back for the unused time, use “Withdraw” under Contracts until ${new Date(planContract.withdrawal_ends_at).toLocaleDateString()} instead.`
    : "There is no refund."

const receiptTexts = {
  en: {
    ended: (date: string) => `The contract ended on ${date}.`,
    ends: (date: string) => `The contract ends on ${date}.`,
    refunding: (amount: string) => `We are refunding ${amount} to your payment method.`,
    refundPending: (amount: string) => `We started the refund of ${amount}; your payment provider is still processing it. We email you when it is complete.`,
    owed: (amount: string) => `We owe you ${amount}; our team will refund it to your payment method within 14 days.`,
    alreadyReceived: "We already received a withdrawal or cancellation of this contract and are carrying it out. Nothing is refunded twice.",
    pending: (refund: string | null) =>
      `Your declaration is recorded. Our payment provider did not respond, so we are finishing it automatically${refund ? `, including the refund of ${refund},` : ""} and will email you.`,
    alreadyEnded: (date: string | null) => `This contract has already ended${date ? ` or ends on ${date}` : ""}. Nothing else changes.`,
    reviewExtraordinary: "Our team reviews the reason you gave and confirms by email when the contract ends. Until then nothing changes.",
    reviewDate: "Our team checks the end date you asked for against the term of your contract and confirms by email when it ends. Until then nothing changes.",
    reviewSupport: "Our payment provider needs a manual step for this contract, so our team finishes it and confirms by email when the contract ends and what is refunded.",
    notCarriedOut: "We recorded your declaration, but could not carry it out automatically. Our team will process it and reply by email.",
  },
  de: {
    ended: (date: string) => `Der Vertrag endete am ${date}.`,
    ends: (date: string) => `Der Vertrag endet am ${date}.`,
    refunding: (amount: string) => `Wir erstatten ${amount} auf Ihr Zahlungsmittel.`,
    refundPending: (amount: string) =>
      `Wir haben die Erstattung von ${amount} veranlasst; Ihr Zahlungsanbieter bearbeitet sie noch. Wir informieren Sie per E-Mail, sobald sie abgeschlossen ist.`,
    owed: (amount: string) => `Wir schulden Ihnen ${amount}; unser Team erstattet den Betrag innerhalb von 14 Tagen auf Ihr Zahlungsmittel.`,
    alreadyReceived: "Für diesen Vertrag liegt uns bereits ein Widerruf oder eine Kündigung vor, die wir gerade ausführen. Nichts wird doppelt erstattet.",
    pending: (refund: string | null) =>
      `Ihre Erklärung ist erfasst. Unser Zahlungsdienstleister hat nicht geantwortet; wir schließen die Bearbeitung automatisch ab${refund ? `, einschließlich der Erstattung von ${refund},` : ""} und informieren Sie per E-Mail.`,
    alreadyEnded: (date: string | null) => `Dieser Vertrag ist bereits beendet${date ? ` oder endet am ${date}` : ""}. Sonst ändert sich nichts.`,
    reviewExtraordinary: "Unser Team prüft den angegebenen Grund und bestätigt Ihnen per E-Mail, wann der Vertrag endet. Bis dahin ändert sich nichts.",
    reviewDate: "Unser Team prüft das gewünschte Vertragsende anhand der Laufzeit Ihres Vertrags und bestätigt Ihnen per E-Mail, wann er endet. Bis dahin ändert sich nichts.",
    reviewSupport:
      "Unser Zahlungsdienstleister braucht für diesen Vertrag einen manuellen Schritt; unser Team schließt die Bearbeitung ab und bestätigt Ihnen per E-Mail, wann der Vertrag endet und was erstattet wird.",
    notCarriedOut: "Wir haben Ihre Erklärung erfasst, konnten sie aber nicht automatisch ausführen. Unser Team bearbeitet sie und antwortet per E-Mail.",
  },
}

const endText = (type: string, date: string, text: (typeof receiptTexts)[Locale]): string =>
  type === "withdrawal" ? text.ended(date) : text.ends(date)

/**
 * What the confirmation page tells the customer once they confirmed a
 * withdrawal or cancellation with the emailed link.
 */
const declarationReceiptText = (receipt: ContractDeclarationReceiptData, locale: Locale = "en"): string => {
  const text = receiptTexts[locale]
  const intl = intlLocale(locale)
  const date = receipt.effective_at ? formatDate(receipt.effective_at, locale) : null
  const currency = receipt.refund_currency ?? "eur"
  const end = date ? endText(receipt.type, date, text) : ""
  const owed = receipt.refund_due_cents ? formatCents(receipt.refund_due_cents, currency, intl) : null
  if (receipt.outcome === "processed") {
    return receipt.refunded_cents ? `${end} ${text.refunding(formatCents(receipt.refunded_cents, currency, intl))}` : end
  }
  if (receipt.outcome === "refund_pending") {
    return `${end} ${text.refundPending(owed ?? "")}`
  }
  if (receipt.outcome === "refund_owed") {
    return `${end} ${text.owed(owed ?? "")}`
  }
  if (receipt.outcome === "already_received") {
    return text.alreadyReceived
  }
  if (receipt.outcome === "processing_failed" || receipt.outcome === "pending") {
    return text.pending(owed)
  }
  if (receipt.outcome === "already_ended") {
    return text.alreadyEnded(date)
  }
  if (receipt.outcome === "needs_review") {
    if (receipt.cancellation_kind === "extraordinary") {
      return text.reviewExtraordinary
    }
    return receipt.requested_effective_date ? text.reviewDate : text.reviewSupport
  }
  return text.notCarriedOut
}

export type { CheckoutResult, CheckoutNotice, PurchaseProgress, Order, OrderRequest, OrderOptions, OrderSummary }
export { checkoutResult, checkoutNotice, purchaseProgress, cancellationQuestion, keyUsageSeverity, planNetCents, catalogAvailable, subscriptionTerms, orderRequest, orderSummary, contractStatus, canWithdraw, declarationReceiptText }
