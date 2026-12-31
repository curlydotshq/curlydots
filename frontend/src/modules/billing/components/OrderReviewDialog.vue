<template>
  <Dialog
    :visible="order !== null"
    modal
    :header="text.header"
    :style="{ width: 'min(40rem, 94vw)' }"
    :closable="!busy"
    @update:visible="(visible) => !visible && emit('close')"
  >
    <template v-if="summary">
      <div class="heading">
        <h3 class="product">{{ summary.product }}</h3>
        <LocaleSwitch v-model="locale" />
      </div>
      <dl class="rows">
        <template v-for="row in summary.rows" :key="row.label">
          <dt>{{ row.label }}</dt>
          <dd>
            {{ row.value }}
            <a v-if="row.usageUrl" :href="row.usageUrl" target="_blank" rel="noopener">
              {{ de ? 'Berechnung' : 'How it’s calculated' }}
            </a>
          </dd>
        </template>
      </dl>

      <label v-if="!isBusiness" class="consent">
        <Checkbox v-model="consent" binary input-id="early-start-consent" />
        <span>{{ de ? billing.early_start_consent_de : billing.early_start_consent }}</span>
      </label>

      <p class="note">
        <a :href="de ? billing.terms_url_de : billing.terms_url" target="_blank" rel="noopener">{{ de ? 'AGB' : 'Terms' }}</a> ·
        <a :href="de ? billing.privacy_url_de : billing.privacy_url" target="_blank" rel="noopener">{{ de ? 'Datenschutz' : 'Privacy' }}</a>
        <template v-if="!isBusiness"> · <a :href="de ? billing.withdrawal_notice_url_de : billing.withdrawal_notice_url" target="_blank" rel="noopener">{{ de ? 'Widerrufsbelehrung' : 'Withdrawal rights' }}</a></template>
        <br />{{ de ? 'Verkäufer' : 'Seller' }}: Sopamo GmbH · {{ billing.support_email }} · {{ billing.support_phone }}
      </p>
    </template>

    <template #footer>
      <Button :label="text.back" severity="secondary" text :disabled="busy" @click="emit('close')" />
      <Button
        :label="text.continue"
        icon="pi pi-arrow-right"
        icon-pos="right"
        :loading="busy"
        :disabled="busy || (!isBusiness && !consent)"
        @click="emit('confirm', !isBusiness && consent, locale)"
      />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Checkbox from "primevue/checkbox"
import Dialog from "primevue/dialog"
import { computed, ref, watch } from "vue"
import { useRoute } from "vue-router"
import type { BillingOverviewData, BillingTaxRateData } from "../../../types/generated"
import { orderSummary } from "../logic/checkout"
import type { Order } from "../logic/checkout"
import { browserLanguages, pickLocale } from "../logic/locale"
import type { Locale } from "../logic/locale"
import LocaleSwitch from "./LocaleSwitch.vue"

const props = defineProps<{
  billing: BillingOverviewData
  order: Order | null
  isBusiness: boolean
  tax: BillingTaxRateData
  busy: boolean
}>()

const emit = defineEmits<{
  confirm: [earlyStartConsent: boolean, locale: Locale]
  close: []
}>()

const consent = ref(false)
watch(
  () => props.order,
  () => {
    consent.value = false
  },
)

const locale = ref<Locale>(pickLocale(useRoute().query.lang, browserLanguages()))
const de = computed(() => locale.value === "de")
const text = computed(() =>
  de.value
    ? {
        header: "Bestellung prüfen",
        back: "Zurück",
        continue: "Weiter zur Zahlung",
      }
    : {
        header: "Review your order",
        back: "Back",
        continue: "Continue to payment",
      },
)

const summary = computed(() => (props.order ? orderSummary(props.billing, props.order, { isBusiness: props.isBusiness, locale: locale.value, tax: props.tax }) : null))
</script>

<style scoped>
.heading {
  display: flex;
  gap: 1rem;
  align-items: center;
  justify-content: space-between;
  margin: 0 0 1rem;
}
.product {
  margin: 0;
  font-size: 1.05rem;
  font-weight: 600;
}
.rows {
  display: grid;
  grid-template-columns: 9rem 1fr;
  gap: 0.6rem 1rem;
  margin: 0 0 1.25rem;
  font-size: 0.9375rem;
}
dt { color: var(--p-text-muted-color); }
dd { margin: 0; line-height: 1.5; }
.rows dd:first-of-type { font-weight: 600; }
.consent {
  display: flex;
  gap: 0.75rem;
  align-items: flex-start;
  padding: 0.9rem;
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
  font-size: 0.9375rem;
  line-height: 1.5;
  cursor: pointer;
}
.consent :deep(.p-checkbox) { margin-top: 0.15rem; }
.note {
  margin: 1rem 0 0;
  font-size: 0.875rem;
  line-height: 1.5;
  color: var(--p-text-muted-color);
}
a { text-decoration: underline; text-underline-offset: 0.25em; }
@media (width < 560px) {
  .rows { grid-template-columns: 1fr; gap: 0.2rem; }
  dd { margin-bottom: 0.6rem; }
}
</style>
