import { trackStep } from "../../../analytics"
import api, { isApiError } from "../../../api"
import type {
  BillingCancellationPreviewData,
  BillingDetailsData,
  BillingOverviewData,
  BillingRedirectData,
  BillingTaxRateData,
  ContractDeclarationIntakeData,
  ContractDeclarationReceiptData,
} from "../../../types/generated"
import type { Order, OrderRequest } from "../logic/checkout"
import type { Locale } from "../logic/locale"

type BillingInterval = "monthly" | "yearly"

/**
 * The company a purchase is for. Both are empty for individuals.
 */
interface BillingDetails {
  company_name: string
  vat_id: string
}

interface BuyerDetails extends BillingDetails {
  country: string | null
}

/**
 * What the buyer confirmed on the order review. Consumers must ask us to start
 * before the withdrawal period ends.
 */
interface OrderConfirmation extends BillingDetails {
  early_start_consent: boolean
  locale: Locale
  terms_version: string
}

/**
 * A withdrawal or cancellation as the customer filled it in. Only cancellations
 * have a kind, a reason and a requested end; an empty end means the earliest
 * possible date.
 */
interface ContractDeclarationForm {
  name: string
  contract_number: string
  email: string
  locale: Locale
  cancellation_kind?: "ordinary" | "extraordinary"
  reason?: string
  requested_effective_date?: string
}

const fetchBilling = async (teamSlug: string, signal?: AbortSignal): Promise<BillingOverviewData> =>
  api.get(`api/teams/${teamSlug}/billing`, { signal }).json<BillingOverviewData>()

const fetchTaxRate = async (teamSlug: string, country: string): Promise<BillingTaxRateData> =>
  api.get(`api/teams/${teamSlug}/billing/tax-rates/${country}`).json<BillingTaxRateData>()

const fetchBillingDetails = async (teamSlug: string): Promise<BillingDetailsData> =>
  api.get(`api/teams/${teamSlug}/billing/details`).json<BillingDetailsData>()

const updateBillingDetails = async (teamSlug: string, details: BuyerDetails): Promise<BillingDetailsData> =>
  api.put(`api/teams/${teamSlug}/billing/details`, { json: details }).json<BillingDetailsData>()

const startCheckout = async (
  teamSlug: string,
  kind: Order["kind"],
  request: OrderRequest & OrderConfirmation,
): Promise<BillingRedirectData> => {
  const redirect = await api
    .post(`api/teams/${teamSlug}/billing/${kind}-checkout`, { json: request })
    .json<BillingRedirectData>()
  trackStep(kind === "plan" ? "Opened plan checkout" : "Opened credit checkout")
  return redirect
}

const openPortal = async (teamSlug: string): Promise<BillingRedirectData> =>
  api.post(`api/teams/${teamSlug}/billing/portal`).json<BillingRedirectData>()

const fetchContractInvoice = async (teamSlug: string, contractNumber: string): Promise<BillingRedirectData> =>
  api.get(`api/teams/${teamSlug}/billing/contracts/${contractNumber}/invoice`).json<BillingRedirectData>()

const fetchCancellationPreview = async (teamSlug: string): Promise<BillingCancellationPreviewData> =>
  api.get(`api/teams/${teamSlug}/billing/subscription/cancellation`).json<BillingCancellationPreviewData>()

const cancelSubscription = async (teamSlug: string): Promise<BillingOverviewData> =>
  api.post(`api/teams/${teamSlug}/billing/subscription/cancel`).json<BillingOverviewData>()

const declareContract = async (
  type: "withdraw" | "cancel",
  form: ContractDeclarationForm,
): Promise<ContractDeclarationIntakeData> => {
  await api.get("sanctum/csrf-cookie")
  return api.post(`api/contracts/${type}`, { json: form }).json<ContractDeclarationIntakeData>()
}

/**
 * Confirms a public declaration with the link mailed to the contract's address.
 */
const confirmDeclaration = async (declaration: number, token: string): Promise<ContractDeclarationReceiptData> => {
  await api.get("sanctum/csrf-cookie")
  return api.post("api/contracts/confirm", { json: { declaration, token } }).json<ContractDeclarationReceiptData>()
}

const resumeSubscription = async (teamSlug: string): Promise<BillingOverviewData> =>
  api.post(`api/teams/${teamSlug}/billing/subscription/resume`).json<BillingOverviewData>()

/**
 * The first field error, else the API's message.
 */
const billingErrorMessage = (error: unknown, fallback: string): string => {
  if (!isApiError(error)) {
    return fallback
  }
  const firstFieldError = Object.values(error.data?.errors ?? {})[0]?.[0]
  return firstFieldError ?? error.data?.message ?? fallback
}

export type { BillingInterval, BillingDetails, BuyerDetails, OrderConfirmation, ContractDeclarationForm }
export {
  billingErrorMessage,
  fetchBilling,
  fetchTaxRate,
  fetchBillingDetails,
  updateBillingDetails,
  startCheckout,
  openPortal,
  fetchContractInvoice,
  fetchCancellationPreview,
  cancelSubscription,
  resumeSubscription,
  declareContract,
  confirmDeclaration,
}
