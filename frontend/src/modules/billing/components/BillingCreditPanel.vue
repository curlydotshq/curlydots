<template>
  <div class="credit" :class="{ 'balance-only': !showsTopUp }">
    <div class="balance">
      <span class="label">Balance</span>
      <strong>{{ formatUsdMicros(billing.credit_balance_usd_micros) }}</strong>
      <p v-if="billing.ai_requests_running">Translations are running. Their cost is deducted when they finish.</p>
      <dl v-if="billing.free_credit_expires_at">
        <div>
          <dt>Purchased</dt>
          <dd>{{ formatUsdMicros(billing.purchased_credit_usd_micros) }} <small>does not expire</small></dd>
        </div>
        <div>
          <dt>Free</dt>
          <dd>
            {{ formatUsdMicros(billing.free_credit_usd_micros) }}
            <small>{{ freeCreditNote }}</small>
          </dd>
        </div>
      </dl>
      <p>
        <RouterLink :to="{ name: 'team-usage', params: { teamSlug } }">View credit usage →</RouterLink>
      </p>
    </div>

    <div v-if="showsTopUp" class="top-up">
      <h3>Add credit</h3>
      <p>One-time purchase. No automatic top-ups. Credit pays for AI translations and for the automatic correction of new ones with technical errors.</p>
      <div v-if="billing.credit_top_ups.length" class="packs">
        <button
          v-for="topUp in billing.credit_top_ups"
          :key="topUp.net_cents"
          type="button"
          class="pack"
          :disabled="!canBuy"
          :aria-label="packLabel(topUp)"
          @click="emit('top-up', topUp.net_cents)"
        >
          <template v-if="isBusiness">
            <strong>{{ formatCents(creditPriceCents(billing, topUp.net_cents), billing.credit_currency) }} <small>plus VAT</small></strong>
            <span>{{ formatUsdMicros(topUp.credit_usd_micros) }} AI credit</span>
          </template>
          <template v-else>
            <strong>{{ formatCents(grossCents(creditPriceCents(billing, topUp.net_cents), tax), billing.credit_currency) }}</strong>
            <span>{{ formatUsdMicros(topUp.credit_usd_micros) }} AI credit</span>
          </template>
        </button>
      </div>
      <CreditAmountForm :billing="billing" :is-business="isBusiness" :tax="tax" :disabled="!canBuy" @review="(cents) => emit('top-up', cents)" />
      <p class="terms">{{ isBusiness ? "" : `Prices: ${taxNote(tax)}. ` }}Stripe calculates the final tax from your address and shows the total before you pay.</p>
    </div>

    <div v-if="billing.credit_transactions.length" class="history">
      <h3>Recent credit</h3>
      <ul>
        <li v-for="(transaction, index) in billing.credit_transactions" :key="index">
          <span>{{ transactionLabel(transaction) }}</span>
          <span class="date">{{ new Date(transaction.created_at).toLocaleDateString() }}</span>
          <span class="amount" :class="{ negative: transaction.amount_usd_micros < 0 }"
            >{{ transaction.amount_usd_micros < 0 ? "" : "+" }}{{ formatUsdMicros(transaction.amount_usd_micros) }}</span
          >
        </li>
      </ul>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed } from "vue"
import type { BillingCreditTopUpData, BillingCreditTransactionData, BillingOverviewData, BillingTaxRateData } from "../../../types/generated"
import { catalogAvailable } from "../logic/checkout"
import { creditPriceCents } from "../logic/creditAmount"
import { formatCents, formatUsdMicros } from "../logic/money"
import { grossCents, taxNote } from "../logic/tax"
import CreditAmountForm from "./CreditAmountForm.vue"

const props = defineProps<{
  billing: BillingOverviewData
  teamSlug: string
  busy: boolean
  isBusiness: boolean
  tax: BillingTaxRateData
  /** Prices need to know who buys. */
  showsTopUp: boolean
}>()

const canBuy = computed(
  () => props.billing.can_manage && !props.busy && catalogAvailable(props.billing),
)

const packLabel = (topUp: BillingCreditTopUpData): string => {
  const credit = formatUsdMicros(topUp.credit_usd_micros)
  const net = creditPriceCents(props.billing, topUp.net_cents)
  return props.isBusiness
    ? `Buy ${credit} AI credit for ${formatCents(net, props.billing.credit_currency)} plus VAT`
    : `Buy ${credit} AI credit for ${formatCents(grossCents(net, props.tax), props.billing.credit_currency)}, ${taxNote(props.tax)}`
}

const formatDate = (iso: string): string => new Date(iso).toLocaleDateString()
const freeCreditNote = computed(() => {
  const expiresAt = props.billing.free_credit_expires_at
  if (!expiresAt) {
    return ""
  }
  return new Date(expiresAt) < new Date() ? `expired on ${formatDate(expiresAt)}` : `expires on ${formatDate(expiresAt)}`
})
const emit = defineEmits<{
  "top-up": [netCents: number]
}>()

const transactionLabel = (transaction: BillingCreditTransactionData): string => {
  if (transaction.type === "purchase" && transaction.paid_cents !== null && transaction.paid_currency) {
    return `Purchase (${formatCents(transaction.paid_cents, transaction.paid_currency)})`
  }
  if (transaction.type === "refund") {
    return "Refund"
  }
  return transaction.expires_at ? `Free starter credit, valid until ${formatDate(transaction.expires_at)}` : "Free starter credit"
}
</script>

<style scoped>
.credit {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 3fr);
}
.balance, .top-up, .history {
  padding: 2rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
}
.balance {
  border-right: 1px solid var(--p-content-border-color);
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
}
.label {
  color: var(--p-text-muted-color);
  font-size: 0.9375rem;
}
.balance strong {
  font-family: var(--font-mono);
  font-size: 2rem;
  font-weight: 400;
  letter-spacing: -0.03em;
}
p {
  margin: 0.35rem 0 0;
  font-size: 0.9375rem;
  line-height: 1.55;
  color: var(--p-text-muted-color);
}
p a {
  color: var(--p-text-color);
  font-weight: 500;
}
dl {
  display: grid;
  gap: 0.3rem;
  margin: 0.25rem 0 0;
  font-size: 0.9375rem;
}
dl div {
  display: flex;
  justify-content: space-between;
  gap: 1rem;
}
dt { color: var(--p-text-muted-color); }
dd { margin: 0; text-align: right; }
dd small { color: var(--p-text-muted-color); margin-left: 0.35rem; }
.terms {
  font-size: 0.875rem;
  margin-top: 0.9rem;
}
h3 {
  margin: 0;
  font-size: 1rem;
  font-weight: 500;
}
.packs {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 0.75rem;
  margin-top: 1rem;
}
.pack {
  display: grid;
  gap: 0.2rem;
  padding: 0.9rem 0.75rem;
  border: 1px solid var(--p-surface-600);
  background: var(--p-surface-900);
  border-radius: var(--p-content-border-radius);
  color: inherit;
  font: inherit;
  cursor: pointer;
  text-align: center;
  transition: background 0.15s ease, border-color 0.15s ease;
}
.pack:hover:not(:disabled) {
  border-color: var(--p-surface-500);
  background: var(--p-surface-800);
}
.pack:focus-visible {
  outline: 2px solid var(--p-primary-color);
  outline-offset: 2px;
}
.pack:disabled {
  cursor: not-allowed;
  opacity: 0.55;
}
.pack strong { font-size: 1.25rem; font-weight: 500; }
.pack strong small { font-size: 0.8125rem; font-weight: 500; color: var(--p-text-muted-color); }
.pack span {
  font-size: 0.875rem;
  color: var(--p-text-muted-color);
}
.history { grid-column: 1 / -1; }
.balance-only .history { grid-column: auto; }
.balance-only .balance:last-child {
  grid-column: 1 / -1;
  border-right: 0;
}
ul {
  list-style: none;
  margin: 0.75rem 0 0;
  padding: 0;
  font-size: 0.9375rem;
}
li {
  display: grid;
  grid-template-columns: 1fr auto 7rem;
  gap: 1rem;
  padding: 0.55rem 0;
  border-top: 1px solid var(--p-content-border-color);
}
.date { color: var(--p-text-muted-color); }
.amount {
  text-align: right;
  font-family: var(--font-mono);
  font-size: 0.875rem;
}
.amount.negative { color: var(--p-text-muted-color); }
@media (max-width: 900px) {
  .credit { grid-template-columns: minmax(0, 1fr); }
  .balance { border-right: 0; }
  .balance-only .balance { border-bottom: 0; }
  .packs { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
</style>
