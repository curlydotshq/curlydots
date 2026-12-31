<template>
  <section class="declaration" :lang="locale">
    <div class="heading">
      <h1>{{ receipt ? text.doneTitle : text.title }}</h1>
      <LocaleSwitch v-model="locale" />
    </div>

    <div v-if="receipt" class="receipt" role="status">
      <dl>
        <dt>{{ text.contractNumber }}</dt>
        <dd>{{ receipt.contract_number }}</dd>
        <dt>{{ text.declaration }}</dt>
        <dd>{{ receipt.type === "withdrawal" ? text.withdrawal : text.cancellation }}</dd>
        <dt>{{ text.received }}</dt>
        <dd>{{ formatDateTime(receipt.received_at, locale) }}</dd>
      </dl>
      <p>{{ receiptText }}</p>
      <p v-if="receipt.receipt_sent" class="hint">{{ text.receiptSent }}</p>
    </div>

    <Message v-else-if="gone || !linkComplete" severity="warn" :closable="false">{{ text.invalid }}</Message>

    <template v-else>
      <p class="lead">{{ text.lead }}</p>
      <Message v-if="failure" severity="error" :closable="false">{{ text.failure }}</Message>
      <Button :label="text.button" :loading="submitting" :disabled="submitting" @click="confirm" />
    </template>
  </section>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Message from "primevue/message"
import { computed, ref } from "vue"
import { useRoute } from "vue-router"
import { isApiError } from "../../../api"
import { SUPPORT_EMAIL } from "../../../siteLinks"
import type { ContractDeclarationReceiptData } from "../../../types/generated"
import { confirmDeclaration } from "../api/billing"
import LocaleSwitch from "../components/LocaleSwitch.vue"
import { declarationReceiptText } from "../logic/checkout"
import { browserLanguages, formatDateTime, pickLocale } from "../logic/locale"
import type { Locale } from "../logic/locale"

const texts = {
  en: {
    title: "Confirm your declaration",
    doneTitle: "Declaration confirmed",
    lead: "You sent a withdrawal or cancellation of your CurlyDots contract through our public form. Confirm it here so we can end the contract and refund what you are owed. It counts from the time we received it.",
    button: "Confirm",
    contractNumber: "Contract number",
    declaration: "Declaration",
    withdrawal: "Withdrawal",
    cancellation: "Cancellation",
    received: "Received",
    receiptSent: "We also sent this confirmation by email.",
    invalid: `This link is invalid, already used or expired. If you still want to withdraw or cancel, use the form again or email ${SUPPORT_EMAIL}.`,
    failure: `We could not confirm this right now. Please try again, or email ${SUPPORT_EMAIL}.`,
  },
  de: {
    title: "Erklärung bestätigen",
    doneTitle: "Erklärung bestätigt",
    lead: "Sie haben über unser öffentliches Formular einen Widerruf oder eine Kündigung Ihres CurlyDots-Vertrags gesendet. Bestätigen Sie ihn hier, damit wir den Vertrag beenden und Ihnen zustehende Beträge erstatten. Maßgeblich ist der Zeitpunkt des Eingangs.",
    button: "Bestätigen",
    contractNumber: "Vertragsnummer",
    declaration: "Erklärung",
    withdrawal: "Widerruf",
    cancellation: "Kündigung",
    received: "Eingegangen",
    receiptSent: "Diese Bestätigung haben wir Ihnen auch per E-Mail gesendet.",
    invalid:
      `Dieser Link ist ungültig, wurde bereits verwendet oder ist abgelaufen. Wenn Sie weiterhin widerrufen oder kündigen möchten, nutzen Sie das Formular erneut oder schreiben Sie an ${SUPPORT_EMAIL}.`,
    failure: `Das hat gerade nicht geklappt. Bitte versuchen Sie es erneut oder schreiben Sie an ${SUPPORT_EMAIL}.`,
  },
}

const route = useRoute()
const locale = ref<Locale>(pickLocale(route.query.lang, browserLanguages()))
const text = computed(() => texts[locale.value])

const declaration = Number(route.query.declaration)
const token = typeof route.query.token === "string" ? route.query.token : ""
const linkComplete = Number.isInteger(declaration) && declaration > 0 && token !== ""

const receipt = ref<ContractDeclarationReceiptData | null>(null)
const gone = ref(false)
const failure = ref(false)
const submitting = ref(false)
const receiptText = computed(() => (receipt.value ? declarationReceiptText(receipt.value, locale.value) : ""))

/**
 * Confirms only on a button press, so mail scanners that open the link change nothing.
 */
const confirm = async () => {
  submitting.value = true
  failure.value = false
  try {
    receipt.value = await confirmDeclaration(declaration, token)
  } catch (error) {
    if (isApiError(error) && [404, 410, 422].includes(error.response.status)) {
      gone.value = true
    } else {
      failure.value = true
    }
  } finally {
    submitting.value = false
  }
}
</script>

<style scoped>
.declaration {
  display: grid;
  gap: 1rem;
  width: min(34rem, 100%);
  padding: 2rem;
  border: 1px solid var(--p-content-border-color);
  background: var(--p-surface-900);
  border-radius: var(--p-content-border-radius);
}
.heading {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem 1rem;
  align-items: center;
  justify-content: space-between;
}
h1 { margin: 0; font-size: 1.375rem; font-weight: 500; }
.lead { margin: 0; color: var(--p-text-muted-color); line-height: 1.5; }
.declaration > :deep(.p-button) { justify-self: start; }
.hint { color: var(--p-text-muted-color); font-size: 0.9375rem; }
.receipt p { margin: 0 0 0.75rem; line-height: 1.5; }
.receipt dl {
  display: grid;
  grid-template-columns: 10rem 1fr;
  gap: 0.4rem 1rem;
  margin: 0 0 1rem;
  font-size: 0.9375rem;
}
.receipt dt { color: var(--p-text-muted-color); }
.receipt dd { margin: 0; }
@media (width < 520px) {
  .receipt dl { grid-template-columns: 1fr; gap: 0.1rem; }
  .receipt dd { margin-bottom: 0.5rem; }
}
</style>
