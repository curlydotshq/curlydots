<template>
  <div class="daily-chart" :style="{ height: `${height}px` }">
    <canvas ref="canvas" role="img" :aria-label="label" />
  </div>
</template>

<script setup lang="ts">
import {
  BarController,
  BarElement,
  CategoryScale,
  Chart,
  Legend,
  LinearScale,
  LineController,
  LineElement,
  PointElement,
  Tooltip,
} from "chart.js"
import type { ChartConfiguration } from "chart.js"
import { onBeforeUnmount, onMounted, ref, watch } from "vue"

import { dailyChartConfig } from "../logic/dailyChart"
import type { ChartAxis, ChartSeries } from "../logic/dailyChart"

Chart.register(
  BarController,
  BarElement,
  CategoryScale,
  Legend,
  LinearScale,
  LineController,
  LineElement,
  PointElement,
  Tooltip,
)

const props = withDefaults(
  defineProps<{
    /** Read by screen readers in place of the drawing */
    label: string
    /** ISO dates, one per value of each series */
    days: string[]
    series: ChartSeries[]
    left: ChartAxis
    right?: ChartAxis
    height?: number
  }>(),
  { height: 320, right: undefined },
)

const canvas = ref<HTMLCanvasElement>()
let chart: Chart<"bar" | "line", (number | null)[], string> | undefined

const config = (): ChartConfiguration<"bar" | "line", (number | null)[], string> => dailyChartConfig(props)

onMounted(async () => {
  if (!canvas.value) {
    return
  }
  chart = new Chart(canvas.value, config())
  // The canvas does not redraw by itself once the web font has loaded
  await document.fonts.ready
  chart?.update("none")
})

watch(
  () => [props.days, props.series, props.left, props.right],
  () => {
    if (!chart) {
      return
    }
    const { data, options } = config()
    chart.data = data
    chart.options = options ?? {}
    chart.update("none")
  },
)

onBeforeUnmount(() => {
  chart?.destroy()
  chart = undefined
})
</script>

<style scoped>
.daily-chart {
  position: relative;
  min-width: 0;
}
</style>
