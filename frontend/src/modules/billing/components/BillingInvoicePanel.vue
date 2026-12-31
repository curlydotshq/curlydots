<template>
  <div class="panel">
    <div v-if="failed" role="alert">
      <p class="hint">Could not load your invoice and payment details from Stripe.</p>
      <Button label="Retry" severity="secondary" size="small" icon="pi pi-refresh" @click="emit('retry')" />
    </div>
    <p v-else-if="!details" class="hint" role="status">Loading from Stripe…</p>
    <dl v-else>
      <div v-for="row in rows" :key="row.label">
        <dt>{{ row.label }}</dt>
        <dd :class="{ missing: !row.value }">{{ row.value ?? "Not set" }}</dd>
      </div>
    </dl>
    <Button
      label="Edit on Stripe"
      icon="pi pi-external-link"
      icon-pos="right"
      :loading="opening"
      :disabled="busy"
      @click="emit('open')"
    />
    <p class="hint">Change your payment method, address or email there, and download invoices.</p>
  </div>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import { computed } from "vue"
import type { BillingDetailsData } from "../../../types/generated"
import { countryName, paymentMethodLabel } from "../logic/invoiceDetails"

const props = defineProps<{
  details: BillingDetailsData | undefined
  failed: boolean
  opening: boolean
  busy: boolean
}>()
const emit = defineEmits<{
  open: []
  retry: []
}>()

const rows = computed(() =>
  props.details
    ? [
        { label: "Payment method", value: paymentMethodLabel(props.details.payment_method) },
        { label: "Invoices to", value: props.details.invoice_name },
        { label: "VAT ID", value: props.details.vat_id },
        { label: "Invoice email", value: props.details.email },
        { label: "Address", value: props.details.address },
        { label: "Country", value: countryName(props.details.country) },
      ]
    : [],
)
</script>

<style scoped>
.panel {
  padding: 2rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
}
dl {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 1.5rem 2rem;
  margin: 0 0 1.75rem;
}
dt {
  margin-bottom: 0.25rem;
  font-size: 0.9375rem;
  color: var(--p-text-muted-color);
}
dd {
  margin: 0;
  overflow-wrap: anywhere;
}
.missing { color: var(--p-text-muted-color); }
.hint {
  margin: 0.75rem 0 1rem;
  font-size: 0.9375rem;
  color: var(--p-text-muted-color);
}
.hint:last-child { margin-bottom: 0; }
[role="alert"] { margin-bottom: 1.5rem; }
@media (max-width: 768px) {
  dl { grid-template-columns: minmax(0, 1fr); gap: 1rem; }
}
</style>
