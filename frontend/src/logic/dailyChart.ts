import { Chart } from "chart.js"
import type { ChartConfiguration, ChartDataset } from "chart.js"

import chartTheme from "../chartTheme.ts"

interface ChartSeries {
  name: string
  type: "bar" | "line"
  color: string
  data: (number | null)[]
  /** Length of the dashes of a line; solid without it */
  dash?: number
  axis?: "left" | "right"
  /** How the tooltip shows a value */
  format: (value: number | null) => string
}

interface ChartAxis {
  title?: string
  format: (value: number) => string
  max?: number
}

interface DailyChart {
  days: string[]
  series: ChartSeries[]
  left: ChartAxis
  right?: ChartAxis
}

const dayLabel = (day: string): string =>
  new Date(`${day}T00:00:00`).toLocaleDateString(undefined, { month: "short", day: "numeric" })

const axis = (options: ChartAxis, position: "left" | "right") => ({
  position,
  beginAtZero: true,
  max: options.max,
  // Bars of the same day stack; lines keep their own values
  stacked: position === "left",
  border: { display: false },
  grid: { color: chartTheme.line, drawOnChartArea: position === "left" },
  title: { display: Boolean(options.title), text: options.title ?? "", color: chartTheme.axis },
  ticks: {
    color: chartTheme.axis,
    maxTicksLimit: 6,
    callback: (value: number | string) => options.format(Number(value)),
  },
})

const dataset = (series: ChartSeries): ChartDataset<"bar" | "line", (number | null)[]> => {
  const shared = {
    label: series.name,
    data: series.data,
    backgroundColor: series.color,
    borderColor: series.color,
    yAxisID: series.axis ?? "left",
  }

  return series.type === "bar"
    ? { ...shared, type: "bar", stack: "bars", order: 1, categoryPercentage: 0.7, barPercentage: 1, pointStyle: "rect" }
    : {
        ...shared,
        type: "line",
        // Each line gets its own stack, so lines never add up
        stack: series.name,
        order: 0,
        borderWidth: 2,
        borderDash: series.dash ? [series.dash, series.dash] : [],
        pointRadius: 0,
        pointHoverRadius: 4,
        pointStyle: "line",
      }
}

const dailyChartConfig = (chart: DailyChart): ChartConfiguration<"bar" | "line", (number | null)[], string> => ({
  type: chart.series.some((series) => series.type === "bar") ? "bar" : "line",
  data: { labels: chart.days.map((day) => dayLabel(day)), datasets: chart.series.map((series) => dataset(series)) },
  options: {
    animation: false,
    maintainAspectRatio: false,
    interaction: { mode: "index", intersect: false },
    font: { family: chartTheme.font },
    scales: {
      // oxlint-disable-next-line id-length -- Chart.js names the horizontal axis "x"
      x: {
        stacked: true,
        border: { color: chartTheme.line },
        grid: { display: false },
        ticks: { color: chartTheme.axis, maxRotation: 0, autoSkipPadding: 16 },
      },
      left: axis(chart.left, "left"),
      ...(chart.right ? { right: axis(chart.right, "right") } : {}),
    },
    plugins: {
      legend: {
        position: "top",
        align: "start",
        labels: {
          color: chartTheme.legend,
          usePointStyle: true,
          pointStyleWidth: 22,
          padding: 18,
          font: { size: 14 },
          // Chart.js draws every line solid here, which makes a dashed line look like a solid one of its color
          generateLabels: (instance) =>
            Chart.defaults.plugins.legend.labels.generateLabels(instance).map((item) => {
              const dash = chart.series[item.datasetIndex ?? 0]?.dash
              return dash ? Object.assign(item, { lineDash: [dash, dash] }) : item
            }),
        },
      },
      tooltip: {
        backgroundColor: chartTheme.tooltip,
        borderColor: chartTheme.tooltipBorder,
        borderWidth: 1,
        usePointStyle: true,
        itemSort: (first, second) => first.datasetIndex - second.datasetIndex,
        callbacks: {
          label: ({ datasetIndex, dataIndex }) => {
            const series = chart.series[datasetIndex]
            return ` ${series.name}: ${series.format(series.data[dataIndex] ?? null)}`
          },
        },
      },
    },
  },
})

export { dailyChartConfig }
export type { ChartAxis, ChartSeries, DailyChart }
