<template>
  <DailyChart
    :label="billingEnabled ? 'Daily AI credit used and requests' : 'Daily succeeded and failed requests'"
    :days="daily.map((day) => day.date)"
    :series="series"
    :left="billingEnabled ? { title: 'AI credit (USD)', format: formatAxisUsd } : requestsAxis"
    :right="billingEnabled ? requestsAxis : undefined"
    :height="300"
  />
</template>

<script setup lang="ts">
import { computed } from "vue"

import DailyChart from "../../../components/DailyChart.vue"
import type { ChartSeries } from "../../../logic/dailyChart"
import type { TeamAiUsageDailyData } from "../../../types/generated"
import { formatAxisUsd, formatCount, formatUsd } from "../../aiUsage/logic/report"

const props = defineProps<{
  daily: TeamAiUsageDailyData[]
  billingEnabled: boolean
}>()

const requestsAxis = { title: "Requests", format: (value: number) => formatCount(Math.round(value)) }
const formatRequests = (value: number | null): string => formatCount(Math.round(value ?? 0))

const series = computed<ChartSeries[]>(() =>
  props.billingEnabled
    ? [
        {
          name: "AI credit used",
          type: "bar",
          color: "#6b7280",
          data: props.daily.map((day) => (day.charged_usd_micros ?? day.billed_usd_micros) / 1_000_000),
          format: (value) => formatUsd(Math.round((value ?? 0) * 1_000_000)),
        },
        {
          name: "Requests",
          type: "line",
          color: "#ffffff",
          dash: 4,
          axis: "right",
          data: props.daily.map((day) => day.requests),
          format: formatRequests,
        },
      ]
    : [
        {
          name: "Succeeded",
          type: "bar",
          color: "#6b7280",
          data: props.daily.map((day) => Math.max(0, day.requests - day.failed_requests)),
          format: formatRequests,
        },
        {
          name: "Failed",
          type: "bar",
          color: "#ef4444",
          data: props.daily.map((day) => day.failed_requests),
          format: formatRequests,
        },
      ],
)
</script>
