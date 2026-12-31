<template>
  <form class="amount-form" novalidate @submit.prevent="submit">
    <label :for="inputId">Your own credit amount in US dollars</label>
    <div class="fields">
      <InputText
        :id="inputId"
        v-model="amount"
        name="credit-amount"
        inputmode="decimal"
        autocomplete="off"
        enterkeyhint="next"
        required
        :disabled="disabled"
        :invalid="error !== null"
        :aria-invalid="error !== null"
        :aria-describedby="hintId"
        @update:model-value="error = null"
        @blur="validateTyped"
      />
      <Button type="submit" label="Review order" icon="pi pi-arrow-right" icon-pos="right" :disabled="disabled" />
    </div>
    <p :id="hintId" class="hint" :class="{ error }" aria-live="polite">{{ error ?? limits }}</p>
    <p v-if="preview" class="preview">{{ preview }}</p>
  </form>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import InputText from "primevue/inputtext"
import { computed, ref, useId } from "vue"
import type { BillingOverviewData, BillingTaxRateData } from "../../../types/generated"
import { checkCreditAmount, creditPriceCents } from "../logic/creditAmount"
import { formatCents } from "../logic/money"
import { grossCents, taxNote } from "../logic/tax"

const props = defineProps<{
  billing: BillingOverviewData
  isBusiness: boolean
  tax: BillingTaxRateData
  disabled: boolean
}>()
const emit = defineEmits<{
  review: [netCents: number]
}>()

const inputId = useId()
const hintId = `${inputId}-hint`
const amount = ref("")
const error = ref<string | null>(null)
const checked = computed(() => checkCreditAmount(props.billing, amount.value))

const money = (cents: number): string => formatCents(cents, "usd")
const limits = computed(() =>
  props.billing.credit_max_cents > 0
    ? `From ${money(props.billing.credit_min_cents)} to ${money(props.billing.credit_max_cents)}. Use a dot or comma for cents.`
    : "Credit purchases are temporarily unavailable.",
)
const preview = computed(() => {
  const { netCents } = checked.value
  if (netCents === null) {
    return null
  }
  const net = creditPriceCents(props.billing, netCents)
  const price = props.isBusiness
    ? `${formatCents(net, props.billing.credit_currency)} plus applicable VAT`
    : `${formatCents(grossCents(net, props.tax), props.billing.credit_currency)}, ${taxNote(props.tax)}`
  return `${money(netCents)} AI credit for ${price}`
})

const validateTyped = () => {
  if (amount.value.trim() !== "") {
    error.value = checked.value.error
  }
}

const submit = () => {
  const { netCents } = checked.value
  error.value = checked.value.error
  if (netCents === null) {
    document.querySelector<HTMLInputElement>(`#${CSS.escape(inputId)}`)?.focus()
    return
  }
  emit("review", netCents)
}
</script>

<style scoped>
.amount-form { margin-top: 1rem; }
label {
  display: block;
  margin-bottom: 0.35rem;
  font-size: 0.9375rem;
}
.fields {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
}
.fields :deep(.p-inputtext) {
  flex: 1 1 8rem;
  min-width: 0;
  font-size: max(1rem, 1em);
}
p {
  margin: 0.4rem 0 0;
  font-size: 0.875rem;
  line-height: 1.5;
  color: var(--p-text-muted-color);
}
.hint.error { color: var(--danger); }
.preview {
  font-size: 0.9375rem;
  color: var(--p-text-color);
}
</style>
