import { useQuery } from "@tanstack/vue-query"
import type { QueryClient } from "@tanstack/vue-query"
import { computed, toValue } from "vue"
import type { MaybeRefOrGetter } from "vue"

import { fetchBilling } from "../api/billing"

const BILLING_STATUS_STALE_MS = 60_000

/**
 * Shared cached billing status query for the global team status banner and usage page.
 * Shares the `["billing", teamSlug]` cache with BillingPage while avoiding refetches
 * on every navigation within the same team.
 */
const useTeamBillingStatus = (teamSlug: MaybeRefOrGetter<string | undefined>, enabled: MaybeRefOrGetter<boolean>) => {
  const slug = computed(() => toValue(teamSlug) ?? "")

  return useQuery({
    queryKey: computed(() => ["billing", slug.value]),
    queryFn: ({ signal }) => fetchBilling(slug.value, signal),
    enabled: computed(() => toValue(enabled) && slug.value !== ""),
    staleTime: BILLING_STATUS_STALE_MS,
    refetchInterval: false,
    refetchOnWindowFocus: true,
    retry: 1,
  })
}

/**
 * Cancels any in-flight billing fetch before invalidating so a pre-mutation response
 * cannot overwrite the cache as fresh after an AI key or billing change succeeds.
 */
const invalidateTeamBillingStatus = async (queryClient: QueryClient, teamSlug: string): Promise<void> => {
  const billingKey = ["billing", teamSlug]
  await queryClient.cancelQueries({ queryKey: billingKey })
  void queryClient.invalidateQueries({ queryKey: billingKey })
  void queryClient.invalidateQueries({ queryKey: ["dashboard"] })
}

export { BILLING_STATUS_STALE_MS, invalidateTeamBillingStatus, useTeamBillingStatus }
