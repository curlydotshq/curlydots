<template>
    <div class="stat-strip">
        <div v-if="billingEnabled">
            <span class="stat-label">Billed to teams</span>
            <strong class="stat-value">{{ formatUsd(totals.billed_usd_micros) }}</strong>
            <span class="stat-hint"
                >List price {{ formatUsd(totals.list_price_usd_micros) }} · {{ markupPercent }}% markup</span
            >
        </div>
        <div>
            <span class="stat-label">Estimated provider cost</span>
            <strong class="stat-value">{{ formatUsd(totals.provider_cost_usd_micros) }}</strong>
            <span class="stat-hint">Batch savings: {{ formatUsd(totals.batch_savings_usd_micros) }}</span>
        </div>
        <div v-if="billingEnabled">
            <span class="stat-label">Estimated margin</span>
            <strong class="stat-value" :class="{ danger: totals.margin_usd_micros < 0 }">{{ formatUsd(totals.margin_usd_micros) }}</strong>
            <span class="stat-hint">{{ formatShare(marginRate(totals)) }} of billed</span>
        </div>
        <div>
            <span class="stat-label">Batch share</span>
            <strong class="stat-value" :class="{ danger: isBatchShareLow }">{{ formatShare(batchShare(totals)) }}</strong>
            <span class="stat-hint">
                of hosted spend · {{ formatCount(totals.batch_requests) }} of
                {{ formatCount(totals.platform_requests) }} requests
            </span>
        </div>
        <div>
            <span class="stat-label">Requests</span>
            <strong class="stat-value">{{ formatCount(totals.requests) }}</strong>
            <span class="stat-hint">{{ formatCount(totals.platform_requests) }} on our key</span>
        </div>
        <div>
            <span class="stat-label">Tokens in / out</span>
            <strong class="stat-value">{{ formatTokens(totals.input_tokens) }} / {{ formatTokens(totals.output_tokens) }}</strong>
            <span class="stat-hint">{{ formatTokens(totals.cached_input_tokens) }} cached input</span>
        </div>
        <div>
            <span class="stat-label">Failures</span>
            <strong class="stat-value" :class="{ danger: totals.failed_requests > 0 }">{{ formatCount(totals.failed_requests) }}</strong>
            <span class="stat-hint">{{ formatShare(failureRate(totals)) }} of requests</span>
        </div>
        <div>
            <span class="stat-label">Teams' own keys</span>
            <strong class="stat-value">{{ formatCount(totals.team_key_requests) }}</strong>
            <span class="stat-hint"
                >requests · {{ formatUsd(totals.team_key_list_price_usd_micros) }} at list price{{ billingEnabled ? ", not billed" : "" }}</span
            >
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed } from "vue"

import { batchShare, failureRate, formatCount, formatShare, formatTokens, formatUsd, marginRate } from "../logic/report"
import type { UsageMetrics } from "../types"

const LOW_BATCH_SHARE = 0.7

const props = defineProps<{
    totals: UsageMetrics
    markupPercent: number
    billingEnabled: boolean
}>()

const isBatchShareLow = computed(() => {
    const share = batchShare(props.totals)
    return share !== null && share < LOW_BATCH_SHARE
})
</script>

<style scoped>
.danger {
    color: var(--attention);
}
@media (min-width: 1081px) {
    .stat-strip {
        grid-template-columns: repeat(4, minmax(0, 1fr));
    }
}
</style>
