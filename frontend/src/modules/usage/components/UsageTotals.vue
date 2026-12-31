<template>
  <div class="stat-strip">
    <div v-if="billingEnabled">
      <span class="stat-label">AI credit used</span>
      <strong class="stat-value">{{ formatUsdMicros(totals.charged_usd_micros ?? 0) }}</strong>
    </div>
    <div v-if="billingEnabled && balanceMicros !== undefined">
      <span class="stat-label">AI credit remaining now</span>
      <strong class="stat-value">{{ formatUsdMicros(balanceMicros) }}</strong>
    </div>
    <div>
      <span class="stat-label">Requests</span>
      <strong class="stat-value">{{ totals.requests.toLocaleString("en-US") }}</strong>
      <small class="stat-hint">
        {{ totals.failed_requests.toLocaleString("en-US") }} failed<template v-if="totals.team_key_requests">
          · {{ totals.team_key_requests.toLocaleString("en-US") }} with your key</template
        >
      </small>
    </div>
  </div>
</template>

<script setup lang="ts">
import type { TeamAiUsageTotalsData } from "../../../types/generated"
import { formatUsdMicros } from "../../billing/logic/money"

defineProps<{
  totals: TeamAiUsageTotalsData
  billingEnabled: boolean
  balanceMicros?: number
}>()
</script>
