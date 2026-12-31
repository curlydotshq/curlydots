<template>
  <div class="plans">
    <div v-if="!isRunning" class="interval" role="group" aria-label="Billing interval">
      <SelectButton
        v-model="interval"
        :options="intervalOptions"
        option-label="label"
        option-value="value"
        :allow-empty="false"
        aria-label="Billing interval"
      />
      <span v-if="available" class="saving">Yearly: {{ savings.freeMonths }} months free</span>
    </div>

    <div class="cards">
      <article class="plan">
        <header>
          <h3>Free</h3>
          <span v-if="billing.plan === 'free'" class="pill">Current plan</span>
        </header>
        <p class="price"><strong>{{ formatCents(0, billing.currency) }}</strong></p>
        <ul>
          <li><i class="pi pi-check" aria-hidden="true" />Up to {{ billing.free_source_key_limit.toLocaleString("en-US") }} source keys per team</li>
          <li><i class="pi pi-check" aria-hidden="true" />Unlimited languages, projects and seats</li>
          <li v-if="hasFreeCredit">
            <i class="pi pi-check" aria-hidden="true" />{{ formatUsdMicros(billing.starter_credit_usd_micros) }} free AI credit, valid for
            {{ billing.starter_credit_valid_days }} days
          </li>
        </ul>
        <div v-if="billing.plan === 'free' && billing.source_key_limit !== null" class="keys" :class="keyState">
          <div class="keys-label">
            <span>Source keys</span>
            <span>{{ billing.source_keys_used.toLocaleString("en-US") }} / {{ billing.source_key_limit.toLocaleString("en-US") }}</span>
          </div>
          <progress :value="Math.min(billing.source_keys_used, billing.source_key_limit)" :max="billing.source_key_limit" aria-label="Source keys used" />
          <small v-if="keyState === 'full'">The limit is reached. New keys are rejected until you upgrade.</small>
        </div>
      </article>

      <article class="plan">
        <header>
          <h3>Cloud</h3>
          <span v-if="billing.plan === 'cloud'" class="pill">Current plan</span>
        </header>
        <p v-if="available" class="price">
          <strong>{{ formatCents(isBusiness ? netCents : grossCents(netCents, tax), billing.currency) }}</strong>
          <span>/ {{ shownInterval === "yearly" ? "year" : "month" }}</span>
          <span v-if="isBusiness">plus VAT</span>
        </p>
        <p v-else class="price">Price temporarily unavailable</p>
        <p v-if="available && !isBusiness" class="tax">{{ taxNote(tax) }}<template v-if="tax.percent"> · {{ formatCents(netCents, billing.currency) }} net</template></p>
        <ul>
          <li><i class="pi pi-check" aria-hidden="true" />Unlimited source keys</li>
          <li><i class="pi pi-check" aria-hidden="true" />Unlimited languages, projects and seats</li>
          <li><i class="pi pi-check" aria-hidden="true" />Use your own AI key or prepaid credit</li>
        </ul>

        <template v-if="isRunning">
          <p v-if="billing.subscription_cancelled && billing.subscription_ends_at" class="status">
            Cancelled. The plan ends on {{ new Date(billing.subscription_ends_at).toLocaleDateString() }}.
          </p>
          <p v-else-if="!billing.payment_failed" class="status">Runs until cancelled.</p>
          <div v-if="billing.can_manage" class="actions">
            <Button
              v-if="billing.subscription_cancelled"
              label="Keep the Cloud plan"
              size="small"
              :loading="busy"
              :disabled="busy"
              @click="emit('resume')"
            />
            <template v-else-if="cancelQuestion">
              <p class="confirm-text">{{ cancelQuestion }}</p>
              <Button label="Yes, cancel" size="small" severity="danger" :loading="busy" :disabled="busy" @click="emit('cancel')" />
              <Button label="Keep plan" size="small" severity="secondary" text :disabled="busy" @click="emit('keep')" />
            </template>
            <Button v-else label="Cancel subscription" size="small" severity="secondary" text :loading="busy" :disabled="busy" @click="emit('review-cancel')" />
          </div>
        </template>

        <template v-else>
          <p v-if="billing.plan === 'free' && billing.payment_failed_downgrade_at && !activating" class="status">
            Your Cloud plan ended on {{ new Date(billing.payment_failed_downgrade_at).toLocaleDateString() }} because the renewal
            payment failed.<template v-if="billing.subscription_status === 'canceled'"> You owe nothing for it.</template>
          </p>
          <Button
            v-if="activating"
            label="Activating Cloud…"
            loading
            disabled
          />
          <Button
            v-else
            :label="billing.plan === 'cloud' ? 'Restart Cloud' : 'Upgrade to Cloud'"
            icon="pi pi-arrow-right"
            icon-pos="right"
            :disabled="!billing.can_manage || busy || !available"
            :loading="busy"
            @click="emit('upgrade', interval)"
          />
        </template>
      </article>
    </div>
  </div>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import SelectButton from "primevue/selectbutton"
import { computed, ref } from "vue"
import type { BillingOverviewData, BillingTaxRateData } from "../../../types/generated"
import type { BillingInterval } from "../api/billing"
import { catalogAvailable, keyUsageSeverity, planNetCents } from "../logic/checkout"
import { formatCents, formatUsdMicros, yearlySavings } from "../logic/money"
import { grossCents, taxNote } from "../logic/tax"

const props = defineProps<{
  billing: BillingOverviewData
  isBusiness: boolean
  tax: BillingTaxRateData
  busy: boolean
  /** Only a user's first team gets the free credit. */
  hasFreeCredit: boolean
  /** The plan was ordered, but Stripe has not confirmed it yet. */
  activating: boolean
  /** Asked before cancelling, or null while the owner is not cancelling. */
  cancelQuestion: string | null
}>()
const emit = defineEmits<{
  upgrade: [interval: BillingInterval]
  "review-cancel": []
  keep: []
  cancel: []
  resume: []
}>()

const isRunning = computed(() => props.billing.plan === "cloud" && props.billing.subscription_status !== "canceled")
const interval = ref<BillingInterval>(props.billing.plan_interval === "yearly" ? "yearly" : "monthly")
const intervalOptions = [
  { label: "Monthly", value: "monthly" },
  { label: "Yearly", value: "yearly" },
]
// A running plan keeps its interval, so the choice above is only for buying.
const shownInterval = computed(() => (isRunning.value && props.billing.plan_interval === "yearly") || (!isRunning.value && interval.value === "yearly") ? "yearly" : "monthly")
const available = computed(() => catalogAvailable(props.billing))
const netCents = computed(() => planNetCents(props.billing, shownInterval.value))
const savings = computed(() => yearlySavings(props.billing.cloud_monthly_price_cents, props.billing.cloud_yearly_price_cents))
const keyState = computed(() => keyUsageSeverity(props.billing.source_keys_used, props.billing.source_key_limit))
</script>

<style scoped>
.interval {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 1rem;
  padding: 1rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
}
.saving {
  color: var(--p-text-muted-color);
  font-size: 0.9375rem;
  font-weight: 500;
}
.cards {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 1px;
  border-bottom: 1px solid var(--p-content-border-color);
  background: var(--p-content-border-color);
}
.plan {
  display: flex;
  flex-direction: column;
  gap: 1.25rem;
  padding: 2rem var(--page-gutter);
  background: var(--p-content-background);
}
header {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
h3 {
  margin: 0;
  font-size: 1.125rem;
  font-weight: 500;
}
.pill {
  padding: 0.1875rem 0.5rem;
  border-radius: var(--p-content-border-radius);
  background: var(--p-surface-700);
  font-family: var(--font-mono);
  font-size: 0.8125rem;
}
.price {
  margin: 0;
  display: flex;
  align-items: baseline;
  gap: 0.4rem;
  color: var(--p-text-muted-color);
}
.price strong {
  font-family: var(--font-mono);
  font-size: 2rem;
  font-weight: 400;
  letter-spacing: -0.03em;
  color: var(--p-text-color);
}
.tax {
  margin: -0.5rem 0 0;
  font-size: 0.9375rem;
  color: var(--p-text-muted-color);
}
.status {
  margin: auto 0 0;
  font-size: 0.9375rem;
  color: var(--p-text-muted-color);
}
.actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.5rem;
}
.confirm-text {
  flex-basis: 100%;
  margin: 0;
  font-size: 0.9375rem;
  line-height: 1.55;
}
ul {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 0.55rem;
  font-size: 0.9375rem;
}
li i {
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
  margin-right: 0.6rem;
}
.plan > :deep(.p-button) {
  margin-top: auto;
  align-self: flex-start;
}
.plan > .status + :deep(.p-button) { margin-top: 0; }
.keys {
  --bar: var(--p-surface-200);
  margin-top: auto;
  font-size: 0.9375rem;
}
.keys.warn { --bar: var(--attention); }
.keys.full { --bar: var(--danger); }
.keys-label {
  display: flex;
  justify-content: space-between;
  color: var(--p-text-muted-color);
}
.keys small { color: var(--bar); }
progress {
  display: block;
  appearance: none;
  border: none;
  width: 100%;
  height: 4px;
  margin: 0.5rem 0;
  background: var(--p-surface-700);
}
progress::-webkit-progress-bar { background: transparent; }
progress::-webkit-progress-value { background: var(--bar); }
progress::-moz-progress-bar { background: var(--bar); }
@media (max-width: 768px) {
  .cards { grid-template-columns: minmax(0, 1fr); }
}
</style>
