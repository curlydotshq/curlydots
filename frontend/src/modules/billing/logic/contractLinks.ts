import { ref } from "vue"
import type { Ref } from "vue"
import api, { isApiError } from "../../../api"

const available = ref(false)
let pending: Promise<boolean> | undefined

const check = async (): Promise<boolean> => {
  try {
    await api.get("api/contracts")
    available.value = true
    return false
  } catch (error) {
    return isApiError(error) && error.response.status === 404
  }
}

/**
 * Whether the API says that billing is disabled here. It answers 204 while billing is
 * enabled and is asked once per page load. Any other error counts as enabled, because
 * the withdrawal and cancellation pages must stay reachable on the hosted version.
 */
const isBillingDisabled = (): Promise<boolean> => {
  pending ??= check()
  return pending
}

/**
 * Whether to link "Cancel contracts here" and "Withdraw from contract here": only
 * where billing is enabled, so self-hosted installations show no dead links.
 */
const useContractLinksAvailable = (): Ref<boolean> => {
  void isBillingDisabled()
  return available
}

export { isBillingDisabled }
export default useContractLinksAvailable
