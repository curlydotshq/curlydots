<template>
  <div class="github-test-panel">
    <div class="github-test-actions">
      <Button
        type="button"
        label="Test GitHub connection"
        icon="pi pi-check-circle"
        severity="secondary"
        outlined
        :loading="loading"
        :disabled="disabled || loading"
        @click="emit('test')"
      />
      <small v-if="disabled" class="hint-text">
        Enter repository, base branch, and a GitHub access token to test the connection.
      </small>
    </div>

    <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>

    <div v-if="result" class="result-card" :class="{ stale }">
      <div class="result-header">
        <span class="result-summary" :class="result.ok ? 'ok' : 'fail'">
          <i class="pi" :class="result.ok ? 'pi-check-circle' : 'pi-times-circle'" aria-hidden="true" />
          {{ result.summary }}
        </span>
        <span v-if="result.mode === 'mock'" class="meta-pill">Mock mode</span>
        <span v-if="stale" class="meta-pill stale-pill">Outdated — settings changed</span>
      </div>

      <p v-if="result.token_expires_at" class="token-expiry">
        Token expires: <code>{{ result.token_expires_at }}</code>
      </p>

      <ul class="check-list">
        <li v-for="check in result.checks" :key="check.key" class="check-item" :class="check.status">
          <i class="pi check-icon" :class="iconFor(check.status)" aria-hidden="true" />
          <div class="check-body">
            <strong>{{ check.label }}</strong>
            <span>{{ check.message }}</span>
          </div>
        </li>
      </ul>
    </div>
  </div>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Message from "primevue/message"

import type { GithubConnectionTestResponseData } from "../../../../types/generated"

defineProps<{
  loading: boolean
  disabled: boolean
  stale: boolean
  error: string
  result: GithubConnectionTestResponseData | null
}>()

const emit = defineEmits<{
  test: []
}>()

const iconFor = (status: string): string => {
  if (status === "pass") {
    return "pi-check-circle"
  }
  if (status === "warning") {
    return "pi-exclamation-triangle"
  }
  if (status === "fail") {
    return "pi-times-circle"
  }
  return "pi-minus-circle"
}
</script>

<style scoped>
.github-test-panel {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  margin-top: 0.25rem;
}
.github-test-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.75rem;
}
.hint-text {
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}
.result-card {
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
  padding: 1rem 1.125rem;
  background: var(--p-content-background);
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}
.result-card.stale {
  opacity: 0.75;
}
.result-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
}
.result-summary {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  font-weight: 600;
  font-size: 0.9375rem;
}
.result-summary.ok {
  color: var(--p-green-400, #4ade80);
}
.result-summary.fail {
  color: var(--danger);
}
.meta-pill {
  font-family: var(--font-mono);
  font-size: 0.75rem;
  padding: 0.125rem 0.5rem;
  border-radius: var(--p-content-border-radius);
  background: var(--p-content-hover-background);
  color: var(--p-text-muted-color);
}
.stale-pill {
  color: var(--attention);
}
.token-expiry {
  margin: 0;
  font-size: 0.875rem;
  color: var(--p-text-muted-color);
}
.token-expiry code {
  font-family: var(--font-mono);
}
.check-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.625rem;
}
.check-item {
  display: flex;
  align-items: flex-start;
  gap: 0.625rem;
  font-size: 0.875rem;
  line-height: 1.45;
}
.check-icon {
  margin-top: 0.15rem;
  flex-shrink: 0;
}
.check-item.pass .check-icon {
  color: var(--p-green-400, #4ade80);
}
.check-item.warning .check-icon {
  color: var(--attention);
}
.check-item.fail .check-icon {
  color: var(--danger);
}
.check-item.skipped .check-icon,
.check-item.skipped .check-body {
  color: var(--p-text-muted-color);
}
.check-body {
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
}
.check-body strong {
  font-weight: 500;
}
.check-body span {
  color: var(--p-text-muted-color);
}
.check-item.fail .check-body span {
  color: var(--p-text-color);
}
</style>
