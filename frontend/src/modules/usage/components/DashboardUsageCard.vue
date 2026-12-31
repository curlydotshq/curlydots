<template>
  <section aria-labelledby="dashboard-usage-title">
    <header class="section-bar">
      <h2 id="dashboard-usage-title">AI usage</h2>
      <p>{{ teamName }} · {{ monthLabel }}</p>
      <RouterLink :to="{ name: 'team-usage', params: { teamSlug } }">View usage →</RouterLink>
    </header>

    <div v-if="usageQuery.isPending.value" class="stat-strip" role="status" aria-label="Loading usage">
      <div><Skeleton width="8rem" height="3.75rem" /></div>
    </div>
    <p v-else-if="!usage" class="page-section muted">Usage is not available right now.</p>
    <div v-else class="stat-strip">
      <div v-if="usage.billing_enabled">
        <span class="stat-label">AI credit used this month</span>
        <strong class="stat-value">{{ formatUsdMicros(usage.totals.charged_usd_micros ?? 0) }}</strong>
      </div>
      <div>
        <span class="stat-label">Requests</span>
        <strong class="stat-value">{{ usage.totals.requests.toLocaleString("en-US") }}</strong>
      </div>
      <div v-if="billing">
        <span class="stat-label">AI credit remaining</span>
        <strong class="stat-value">{{ formatUsdMicros(billing.credit_balance_usd_micros) }}</strong>
      </div>
    </div>

    <footer v-if="billing?.ai_paused || billing?.credit_low" :class="{ neutral: missingCredit }">
      <i class="pi" :class="billing.ai_paused ? 'pi-pause-circle' : 'pi-exclamation-triangle'" aria-hidden="true" />
      <span v-if="billing.credit_low">AI credit is running low. New translations pause when it is used up.</span>
      <span v-else-if="billing.payment_failed">A payment failed, so AI translation is paused.</span>
      <span v-else-if="billing.ai_paused_reason === 'key_rejected'"
        >The AI provider rejected your team's own key, so AI translation is paused.</span
      >
      <span v-else-if="billing.ai_paused_reason === 'plan_required'"
        >Your team's own AI key needs the Cloud plan, so AI translation is paused.</span
      >
      <span v-else-if="missingCredit">{{ missingCredit }}</span>
      <span v-else-if="billing.ai_paused_reason === 'insufficient_credit'"
        >AI credit is used up, so AI translation is paused.</span
      >
      <span v-else>Hosted AI is temporarily paused.</span>
      <RouterLink
        v-if="billing.ai_paused_reason === 'key_rejected'"
        :to="{ name: 'team-settings', params: { teamSlug }, query: { section: 'ai-key' } }"
        >Open team settings →</RouterLink
      >
      <RouterLink v-else :to="{ name: 'team-billing', params: { teamSlug } }">Open billing →</RouterLink>
    </footer>
  </section>
</template>

<script setup lang="ts">
import { useQuery } from "@tanstack/vue-query"
import Skeleton from "primevue/skeleton"
import { computed } from "vue"

import useAuthStore from "../../auth/stores/auth"
import { fetchBilling } from "../../billing/api/billing"
import { formatUsdMicros } from "../../billing/logic/money"
import { missingCreditMessage } from "../../billing/logic/starterCredit"
import useStarterCredit from "../../billing/logic/useStarterCredit"
import fetchUsage from "../api/usage"
import { recentMonths } from "../logic/usage"

const props = defineProps<{
  teamSlug: string
  teamName: string
}>()

const authStore = useAuthStore()
const monthLabel = recentMonths(new Date(), 1)[0].label

// The project cards refresh while texts are missing, so the balance and its notice keep up.
const refetchInterval = 30_000
const usageQuery = useQuery({
  queryKey: computed(() => ["usage", props.teamSlug, "current", 1]),
  queryFn: () => fetchUsage(props.teamSlug),
  refetchInterval,
})
const billingQuery = useQuery({
  queryKey: computed(() => ["billing", props.teamSlug]),
  queryFn: () => fetchBilling(props.teamSlug),
  refetchInterval,
  enabled: computed(() => authStore.user?.billing_enabled === true),
})
const { data: starterCredit } = useStarterCredit()
const usage = usageQuery.data
const billing = computed(() => (usage.value?.billing_enabled ? billingQuery.data.value : undefined))
const missingCredit = computed(() =>
  billing.value?.ai_paused_reason === "insufficient_credit"
    ? missingCreditMessage(billing.value, props.teamSlug, starterCredit.value)
    : null,
)
</script>

<style scoped>
.muted {
  margin: 0;
  color: var(--p-text-muted-color);
}
a:hover {
  text-decoration: underline;
  text-underline-offset: 0.25em;
}
footer {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.5rem 0.75rem;
  padding: 1rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
}
footer:not(.neutral) i,
footer:not(.neutral) span {
  color: var(--attention);
}
footer span {
  flex: 1;
}
</style>
