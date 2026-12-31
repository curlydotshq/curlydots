<template>
  <div class="summary">
    <div class="stat-strip">
      <div>
        <span class="stat-label">Acceptable</span>
        <strong class="stat-value">{{ formatShare(summary.effective.acceptable_rate) }}</strong>
        <span class="stat-hint">{{ summary.effective.counts.acceptable }} of {{ summary.total }} cases</span>
      </div>
      <div>
        <span class="stat-label">Major or critical</span>
        <strong class="stat-value" :class="{ danger: (summary.effective.major_or_critical_rate ?? 0) > 0 }">{{
          formatShare(summary.effective.major_or_critical_rate)
        }}</strong>
        <span class="stat-hint"
          >{{ summary.effective.counts.major }} major · {{ summary.effective.counts.critical }} critical</span
        >
      </div>
      <div>
        <span class="stat-label">Minor / needs context</span>
        <strong class="stat-value"
          >{{ summary.effective.counts.minor }} / {{ summary.effective.counts.needs_context }}</strong
        >
        <span class="stat-hint">{{ summary.effective.counts.unjudged }} not judged</span>
      </div>
      <div>
        <span class="stat-label">Failures</span>
        <strong class="stat-value" :class="{ danger: summary.execution_failures + summary.judge_failures > 0 }">
          {{ summary.execution_failures }} / {{ summary.judge_failures }}
        </strong>
        <span class="stat-hint">execution / judge (count as not accepted)</span>
      </div>
      <div>
        <span class="stat-label">Human review</span>
        <strong class="stat-value">{{ summary.reviewed }} / {{ summary.total }}</strong>
        <span class="stat-hint">{{
          summary.reviewed === summary.total ? "All outcomes reviewed" : "Unreviewed outcomes are provisional"
        }}</span>
      </div>
      <div>
        <span class="stat-label">Cost</span>
        <strong class="stat-value">{{ formatCost(summary.usage.pipeline_cost) }}</strong>
        <span class="stat-hint">judge {{ formatCost(summary.usage.judge_cost) }}</span>
        <span v-if="summary.usage.pipeline_cost === null || summary.usage.judge_cost === null" class="stat-hint"
          >Unknown when rates are missing or a call used cached-input/reasoning tokens (only base rates can be
          set).</span
        >
      </div>
      <div>
        <span class="stat-label">Base tokens (in / out)</span>
        <strong class="stat-value"
          >{{ formatTokens(summary.usage.pipeline_prompt_tokens) }} /
          {{ formatTokens(summary.usage.pipeline_completion_tokens) }}</strong
        >
        <span class="stat-hint">
          judge {{ formatTokens(summary.usage.judge_prompt_tokens) }} /
          {{ formatTokens(summary.usage.judge_completion_tokens) }}
        </span>
      </div>
      <div>
        <span class="stat-label">Avg latency</span>
        <strong class="stat-value">{{ formatLatency(summary.usage.avg_pipeline_latency_ms) }}</strong>
        <span class="stat-hint">judge {{ formatLatency(summary.usage.avg_judge_latency_ms) }}</span>
      </div>
    </div>

    <div v-if="hasAutoDifference" class="auto-note">
      Model judge alone: {{ formatShare(summary.auto.acceptable_rate) }} acceptable ·
      {{ formatShare(summary.auto.major_or_critical_rate) }} major or critical (before human overrides).
    </div>

    <table v-if="directions.length > 0" class="direction-table">
      <thead>
        <tr>
          <th>Direction</th>
          <th>Cases</th>
          <th>Acceptable</th>
          <th>Major or critical</th>
          <th>Not judged</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="[direction, block] in directions" :key="direction">
          <td>{{ directionLabel(direction) }}</td>
          <td>{{ block.total }}</td>
          <td>{{ formatShare(block.effective.acceptable_rate) }}</td>
          <td>{{ formatShare(block.effective.major_or_critical_rate) }}</td>
          <td>{{ block.effective.counts.unjudged }}</td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<script setup lang="ts">
import { computed } from "vue"

import { directionLabel, formatCost, formatLatency, formatShare, formatTokens } from "../logic/format"
import type { RunSummary } from "../types"

interface Props {
  summary: RunSummary
}

const props = defineProps<Props>()

const directions = computed(() => Object.entries(props.summary.by_direction))

const hasAutoDifference = computed(
  () =>
    props.summary.reviewed > 0 &&
    (props.summary.auto.acceptable_rate !== props.summary.effective.acceptable_rate ||
      props.summary.auto.major_or_critical_rate !== props.summary.effective.major_or_critical_rate),
)
</script>

<style scoped>
.summary {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.stat-strip {
  grid-template-columns: repeat(4, minmax(0, 1fr));
  border: 1px solid var(--p-content-border-color);
}

.stat-strip > * {
  padding: 1rem 1.25rem;
}

.stat-value {
  font-size: 1.375rem;
}

.auto-note {
  font-size: 0.875rem;
  color: var(--p-text-muted-color);
}

.danger {
  color: var(--attention);
}

.direction-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.9375rem;
}

.direction-table th,
.direction-table td {
  text-align: left;
  padding: 0.35rem 0.5rem;
  border-bottom: 1px solid var(--p-content-border-color);
}

.direction-table th {
  color: var(--p-text-muted-color);
  font-family: var(--font-mono);
  font-size: 0.875rem;
  font-weight: 400;
}

@media (max-width: 720px) {
  .stat-strip {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .direction-table th,
  .direction-table td {
    padding-inline: 0 0.5rem;
    font-size: 0.75rem;
  }
}
</style>
