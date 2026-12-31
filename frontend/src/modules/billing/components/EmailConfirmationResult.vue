<template>
  <Message v-if="isConfirmed !== null" class="page-message" :severity="isConfirmed ? 'success' : 'warn'" closable @close="dismiss">
    <template v-if="isConfirmed">{{ confirmedText }}</template>
    <template v-else>
      This link no longer works. It expired or was sent to another email address.
      <RouterLink :to="{ name: 'settings-profile' }">Get a new link in your profile settings</RouterLink>
    </template>
  </Message>
</template>

<script setup lang="ts">
import { useQuery } from "@tanstack/vue-query"
import Message from "primevue/message"
import { computed } from "vue"
import { useRoute, useRouter } from "vue-router"
import useTeamsStore from "../../teams"
import { fetchBilling } from "../api/billing"
import { formatUsdMicros } from "../logic/money"
import useStarterCredit from "../logic/useStarterCredit"

const props = defineProps<{
  /** Teams with texts that wait for a translation. */
  waitingTeamSlugs: string[]
}>()

const route = useRoute()
const router = useRouter()
const teamsStore = useTeamsStore()
const { data: starterCredit } = useStarterCredit()

// The link in the verification email leads back to the dashboard with its result.
const isConfirmed = computed(() =>
  starterCredit.value && (route.query.verified === "1" || route.query.verified === "0") ? starterCredit.value.email_verified : null,
)

const creditTeamSlug = computed(() => starterCredit.value?.team_slug ?? "")
const { data: creditTeamBilling } = useQuery({
  queryKey: computed(() => ["billing", creditTeamSlug.value]),
  queryFn: () => fetchBilling(creditTeamSlug.value),
  enabled: computed(() => route.query.verified === "1" && creditTeamSlug.value !== ""),
})
const confirmedText = computed(() => {
  const billing = creditTeamBilling.value
  if (!billing?.free_credit_expires_at || billing.free_credit_usd_micros <= 0) {
    return "Your email address is confirmed."
  }
  const teamName = teamsStore.teams.find(({ slug }) => slug === creditTeamSlug.value)?.name ?? "Your team"
  const validUntil = new Date(billing.free_credit_expires_at).toLocaleDateString()
  const waiting = props.waitingTeamSlugs.includes(creditTeamSlug.value) ? " Your missing translations start now." : ""
  return `Your email address is confirmed. ${teamName} has ${formatUsdMicros(billing.free_credit_usd_micros)} of free AI credit, valid until ${validUntil}.${waiting}`
})

const dismiss = () => {
  void router.replace({ query: { ...route.query, verified: undefined } })
}
</script>

<style scoped>
a {
  color: inherit;
  text-decoration: underline;
  text-underline-offset: 0.25em;
}
</style>
