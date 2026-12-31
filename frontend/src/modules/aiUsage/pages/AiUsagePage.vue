<template>
    <AppPage title="AI usage" description="Every request sent to an AI provider, across all teams. Amounts in USD.">
        <template #actions>
                <SelectButton
                    v-model="preset"
                    :options="presetOptions"
                    option-label="label"
                    option-value="value"
                    aria-label="Period"
                    size="small"
                />
                <DatePicker
                    v-model="range"
                    selection-mode="range"
                    date-format="M d, yy"
                    :max-date="today"
                    :manual-input="false"
                    show-icon
                    icon-display="input"
                    size="small"
                    aria-label="Custom period"
                    class="range-picker"
                    @update:model-value="preset = null"
                />
                <Select
                    v-model="feature"
                    :options="featureOptions"
                    option-label="label"
                    option-value="value"
                    aria-label="Feature"
                    size="small"
                />
            </template>

        <div v-if="reportQuery.isPending.value" class="page-state"><ProgressSpinner /></div>
        <div v-else-if="!report" class="page-state" role="alert">
            <p>{{ errorMessage }}</p>
            <Button label="Retry" severity="secondary" icon="pi pi-refresh" @click="reportQuery.refetch()" />
        </div>
        <template v-else>
            <Message v-if="reportQuery.isError.value" class="page-message" severity="error" :closable="false">{{ errorMessage }}</Message>
            <section v-if="comparison">
                <div class="section-bar">
                    <h2>OpenAI cost check</h2>
                    <p>Hosted requests only · {{ comparison.days }} synced UTC days through {{ comparison.through }}</p>
                </div>
                <dl class="stat-strip">
                    <div><dt class="stat-label">OpenAI reported</dt><dd class="stat-value">{{ formatUsd(comparison.reported_usd_micros) }}</dd></div>
                    <div><dt class="stat-label">Our estimate</dt><dd class="stat-value">{{ formatUsd(comparison.estimated_usd_micros) }}</dd></div>
                    <div><dt class="stat-label">Reported minus estimate</dt><dd class="stat-value">{{ formatUsd(comparison.difference_usd_micros) }}</dd></div>
                    <div v-if="billingEnabled"><dt class="stat-label">Billed minus reported</dt><dd class="stat-value">{{ formatUsd(comparison.margin_usd_micros) }}</dd></div>
                </dl>
            </section>
            <EmptyState
                v-if="report.totals.requests === 0"
                illustration="activity"
                title="No AI requests in this period."
            />
            <template v-else>
                <AiUsageSummary :totals="report.totals" :markup-percent="report.markup_percent" :billing-enabled="billingEnabled" />

                <section>
                    <div class="section-bar">
                        <h2>{{ billingEnabled ? "Daily cost and margin" : "Daily cost" }}</h2>
                        <p v-if="billingEnabled">Bars stack to the amount billed. The line shows how much hosted spend ran as batch.</p>
                        <p v-else>The line shows how much of the spend ran as batch.</p>
                    </div>
                    <div class="chart"><AiUsageDailyChart :daily="report.daily" :billing-enabled="billingEnabled" /></div>
                </section>

                <section>
                    <div class="section-bar">
                        <h2>Teams</h2>
                        <p>Expand a team to see its projects. "Own key" counts requests made with the team's provider key.</p>
                    </div>
                    <AiUsageBreakdownTable
                        :rows="report.teams"
                        row-key="team_id"
                        label-header="Team"
                        :label="teamLabel"
                        :billing-enabled="billingEnabled"
                    >
                        <template #expansion="{ row }">
                            <AiUsageBreakdownTable
                                :rows="row.projects"
                                row-key="project_id"
                                label-header="Project"
                                :label="projectLabel"
                                :billing-enabled="billingEnabled"
                                nested
                            />
                        </template>
                    </AiUsageBreakdownTable>
                </section>

                <section>
                    <div class="section-bar">
                        <h2>Providers and models</h2>
                        <p>A low batch share means the batch fallback ran often{{ billingEnabled ? " and the margin shrank" : "" }}.</p>
                    </div>
                    <AiUsageBreakdownTable
                        :rows="report.models"
                        row-key="model"
                        label-header="Provider / model"
                        :label="modelLabel"
                        :billing-enabled="billingEnabled"
                    />
                </section>

                <section>
                    <div class="section-bar">
                        <h2>Failures</h2>
                    </div>
                    <AiUsageFailuresTable v-if="report.failures.length" :failures="report.failures" />
                    <p v-else class="page-state">No failed requests in this period.</p>
                </section>
            </template>
        </template>
    </AppPage>
</template>

<script setup lang="ts">
import { keepPreviousData, useQuery } from "@tanstack/vue-query"
import Button from "primevue/button"
import DatePicker from "primevue/datepicker"
import Message from "primevue/message"
import ProgressSpinner from "primevue/progressspinner"
import Select from "primevue/select"
import SelectButton from "primevue/selectbutton"
import { computed, ref, watch } from "vue"

import AppPage from "../../../components/AppPage.vue"
import EmptyState from "../../../components/EmptyState.vue"
import useAuthStore from "../../auth/stores/auth"
import fetchAiUsageReport from "../api/aiUsage"
import AiUsageBreakdownTable from "../components/AiUsageBreakdownTable.vue"
import AiUsageDailyChart from "../components/AiUsageDailyChart.vue"
import AiUsageFailuresTable from "../components/AiUsageFailuresTable.vue"
import AiUsageSummary from "../components/AiUsageSummary.vue"
import { formatUsd, presetRange, toIsoDate } from "../logic/report"
import type { RangePreset } from "../logic/report"
import type { ModelUsage, ProjectUsage, TeamUsage, UsageFeature } from "../types"

const presetOptions: { label: string; value: RangePreset }[] = [
    { label: "7 days", value: "7d" },
    { label: "30 days", value: "30d" },
    { label: "90 days", value: "90d" },
    { label: "This month", value: "month" },
    { label: "Last month", value: "last-month" },
]

const featureOptions: { label: string; value: UsageFeature | "all" }[] = [
    { label: "All features", value: "all" },
    { label: "Translation", value: "translation" },
    { label: "Automatic corrections", value: "translation_repair" },
    { label: "Translation questions", value: "translation_questions" },
    { label: "Quality checks", value: "translation_qa" },
    { label: "Benchmarks", value: "benchmark" },
    { label: "Terminology", value: "glossary" },
]

const authStore = useAuthStore()
const billingEnabled = computed(() => authStore.user?.billing_enabled === true)

const today = new Date()
const preset = ref<RangePreset | null>("30d")
const range = ref<(Date | null)[] | null>(presetRange("30d", today))
const feature = ref<UsageFeature | "all">("all")

watch(preset, (value) => {
    if (value) {
        range.value = presetRange(value, today)
    }
})

const filters = computed(() => {
    const [start, end] = range.value ?? []
    return start && end
        ? { from: toIsoDate(start), to: toIsoDate(end), feature: feature.value === "all" ? null : feature.value }
        : null
})

const lastFilters = ref(filters.value)
watch(filters, (value) => {
    if (value) {
        lastFilters.value = value
    }
})

const reportQuery = useQuery({
    queryKey: computed(() => ["ai-usage-report", lastFilters.value]),
    queryFn: () => fetchAiUsageReport(lastFilters.value!),
    enabled: computed(() => lastFilters.value !== null),
    placeholderData: keepPreviousData,
})

const report = computed(() => reportQuery.data.value)
const comparison = computed(() => report.value?.openai_reconciliation)
const errorMessage = "Failed to load AI usage."

const teamLabel = (row: TeamUsage): string => row.team_name ?? "Deleted team"
const projectLabel = (row: ProjectUsage): string => row.project_name ?? "No project"
const modelLabel = (row: ModelUsage): string => `${row.provider} / ${row.model}`
</script>

<style scoped>
.range-picker {
    width: 15.5rem;
}
dl,
dd {
    margin: 0;
}
.page-state {
    margin: 0;
}
.chart {
    padding: 1.5rem calc(var(--page-gutter) - 0.75rem);
    border-bottom: 1px solid var(--p-content-border-color);
}
</style>
