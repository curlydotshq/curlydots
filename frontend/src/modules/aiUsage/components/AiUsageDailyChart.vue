<template>
    <DailyChart
        :label="billingEnabled ? 'Daily provider cost, margin and batch share' : 'Daily provider cost and batch share'"
        :days="daily.map((day) => day.date)"
        :series="series"
        :left="{ title: billingEnabled ? 'Billed (USD)' : 'Cost (USD)', format: formatAxisUsd }"
        :right="{ title: 'Batch share', max: 100, format: (value) => `${Math.round(value)}%` }"
    />
</template>

<script setup lang="ts">
import { computed } from "vue"

import DailyChart from "../../../components/DailyChart.vue"
import type { ChartSeries } from "../../../logic/dailyChart"
import { batchShare, formatAxisUsd, formatShare, formatUsd } from "../logic/report"
import type { DailyUsage } from "../types"

const props = defineProps<{
    daily: DailyUsage[]
    billingEnabled: boolean
}>()

const toUsd = (micros: number): number => micros / 1_000_000
const formatTooltipUsd = (value: number | null): string => formatUsd(Math.round((value ?? 0) * 1_000_000))

const series = computed<ChartSeries[]>(() => [
    {
        name: "Provider cost",
        type: "bar",
        color: "#3f3f3f",
        data: props.daily.map((day) => toUsd(day.provider_cost_usd_micros)),
        format: formatTooltipUsd,
    },
    ...(props.billingEnabled
        ? [
              {
                  name: "Margin",
                  type: "bar" as const,
                  color: "#8a8a8a",
                  data: props.daily.map((day) => toUsd(day.margin_usd_micros)),
                  format: formatTooltipUsd,
              },
          ]
        : []),
    {
        name: "Batch share",
        type: "line",
        color: "#ffffff",
        dash: 4,
        axis: "right",
        data: props.daily.map((day) => {
            const share = batchShare(day)
            return share === null ? null : Math.round(share * 1000) / 10
        }),
        format: (value) => formatShare(value === null ? null : value / 100),
    },
])
</script>
