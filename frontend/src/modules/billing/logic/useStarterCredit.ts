import { useQuery, useQueryClient } from "@tanstack/vue-query"
import { computed, watch } from "vue"
import useAuthStore from "../../auth/stores/auth"
import { fetchStarterCredit } from "../api/starterCredit"

/**
 * Whether the signed-in user can still get the starter credit. The email is often
 * confirmed in another tab or on a phone, so this keeps checking until then.
 */
const useStarterCredit = () => {
  const authStore = useAuthStore()
  const queryClient = useQueryClient()
  const query = useQuery({
    queryKey: computed(() => ["starter-credit", authStore.user?.id]),
    queryFn: fetchStarterCredit,
    enabled: computed(() => authStore.user?.billing_enabled === true),
    refetchInterval: ({ state }) => (state.data?.available && !state.data.email_verified ? 20_000 : false),
  })

  // Confirming the email adds the credit, so balances on screen are outdated.
  watch(
    () => query.data.value?.email_verified,
    (isVerified, wasVerified) => {
      if (isVerified && wasVerified === false) {
        void queryClient.invalidateQueries({ queryKey: ["billing"] })
        void queryClient.invalidateQueries({ queryKey: ["dashboard"] })
      }
    },
  )

  return query
}

export default useStarterCredit
