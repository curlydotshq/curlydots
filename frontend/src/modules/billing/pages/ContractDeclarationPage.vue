<template>
  <section class="declaration" :lang="locale">
    <div class="heading">
      <h1 ref="heading" tabindex="-1">{{ sentText ? sentText.title : copy.title }}</h1>
      <LocaleSwitch v-model="locale" />
    </div>

    <div v-if="receipt && sentText" class="receipt">
      <p>
        {{ receipt.receipt_sent ? text.emailSent : text.emailNotSent }} <strong>{{ submitted.email }}</strong>.
        {{ sentText.next }}
      </p>
      <p class="hint">{{ sentText.why }}</p>
      <p>{{ text.receivedOn(formatDateTime(receipt.received_at, locale)) }} {{ sentText.time }}</p>
      <dl>
        <dt>{{ text.contractNumber }}</dt>
        <dd>{{ submitted.contract_number || text.notGiven }}</dd>
        <dt>{{ text.name }}</dt>
        <dd>{{ submitted.name }}</dd>
        <dt>{{ text.email }}</dt>
        <dd>{{ submitted.email }}</dd>
        <dt>{{ text.declaration }}</dt>
        <dd>{{ type === "withdraw" ? text.withdrawalStatement : text.cancellationStatement }}</dd>
        <template v-if="type === 'cancel'">
          <dt>{{ text.kind }}</dt>
          <dd>{{ submitted.cancellation_kind === "extraordinary" ? text.extraordinary : text.ordinary }}</dd>
          <dt>{{ text.requestedEnd }}</dt>
          <dd>{{ submitted.requested_effective_date ? formatDate(submitted.requested_effective_date, locale) : text.earliestPossible }}</dd>
          <template v-if="submitted.reason">
            <dt>{{ text.reason }}</dt>
            <dd class="reason">{{ submitted.reason }}</dd>
          </template>
        </template>
      </dl>
      <p class="hint">
        {{ text.noEmail }}
        <button type="button" class="again" @click="receipt = null">{{ text.sendAgain }}</button>.
      </p>
    </div>

    <form v-else novalidate @submit.prevent="submit">
      <p class="lead">{{ copy.lead }}</p>
      <div class="field">
        <label for="declaration-name">{{ text.name }}</label>
        <InputText id="declaration-name" v-model="form.name" autocomplete="name" :invalid="!!errors.name" />
        <small v-if="errors.name" class="error-text">{{ errors.name[0] }}</small>
      </div>
      <div class="field">
        <label for="declaration-email">{{ text.emailLabel }}</label>
        <InputText id="declaration-email" v-model="form.email" type="email" autocomplete="email" :invalid="!!errors.email" />
        <small class="hint">{{ text.emailHint }}</small>
        <small v-if="errors.email" class="error-text">{{ errors.email[0] }}</small>
      </div>
      <div class="field">
        <label for="declaration-contract">{{ text.contractNumberOptional }}</label>
        <InputText id="declaration-contract" v-model="form.contract_number" placeholder="CD-…" :invalid="!!errors.contract_number" />
        <small class="hint">{{ text.contractNumberHint }}</small>
        <small v-if="errors.contract_number" class="error-text">{{ errors.contract_number[0] }}</small>
      </div>

      <template v-if="type === 'cancel'">
        <fieldset class="field">
          <legend>{{ text.kind }}</legend>
          <label class="choice">
            <RadioButton v-model="form.cancellation_kind" input-id="kind-ordinary" value="ordinary" />
            <span>{{ text.ordinary }}</span>
          </label>
          <label class="choice">
            <RadioButton v-model="form.cancellation_kind" input-id="kind-extraordinary" value="extraordinary" />
            <span>{{ text.extraordinaryChoice }}</span>
          </label>
        </fieldset>
        <div v-if="form.cancellation_kind === 'extraordinary'" class="field">
          <label for="declaration-reason">{{ text.reason }}</label>
          <Textarea id="declaration-reason" v-model="form.reason" rows="3" auto-resize :invalid="!!errors.reason" />
          <small v-if="errors.reason" class="error-text">{{ errors.reason[0] }}</small>
        </div>
        <fieldset class="field">
          <legend>{{ text.requestedEnd }}</legend>
          <label class="choice">
            <RadioButton v-model="endChoice" input-id="end-earliest" value="earliest" />
            <span>{{ text.earliestPossible }}</span>
          </label>
          <label class="choice">
            <RadioButton v-model="endChoice" input-id="end-date" value="date" />
            <span>{{ text.onDate }}</span>
          </label>
          <InputText
            v-if="endChoice === 'date'"
            v-model="form.requested_effective_date"
            type="date"
            :min="today"
            :aria-label="text.requestedEnd"
            :invalid="!!errors.requested_effective_date"
          />
          <small v-if="errors.requested_effective_date" class="error-text">{{ errors.requested_effective_date[0] }}</small>
        </fieldset>
      </template>

      <Message v-if="failure" severity="error" :closable="false">{{ failure }}</Message>
      <Button type="submit" :label="copy.button" :loading="submitting" :disabled="submitting" />
    </form>
  </section>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import InputText from "primevue/inputtext"
import Message from "primevue/message"
import RadioButton from "primevue/radiobutton"
import Textarea from "primevue/textarea"
import { computed, nextTick, reactive, ref } from "vue"
import { useRoute } from "vue-router"
import { isApiError } from "../../../api"
import { SUPPORT_EMAIL } from "../../../siteLinks"
import type { ContractDeclarationIntakeData } from "../../../types/generated"
import { declareContract } from "../api/billing"
import type { ContractDeclarationForm } from "../api/billing"
import LocaleSwitch from "../components/LocaleSwitch.vue"
import { browserLanguages, formatDate, formatDateTime, pickLocale } from "../logic/locale"
import type { Locale } from "../logic/locale"

const props = defineProps<{ type: "withdraw" | "cancel" }>()

const texts = {
  en: {
    withdraw: {
      title: "Withdraw from contract here",
      lead: "Consumers can withdraw from a CurlyDots purchase within 14 days. Tell us who you are and confirm.",
      button: "Confirm withdrawal",
    },
    cancel: {
      title: "Cancel contracts here",
      lead: "Cancel a CurlyDots plan or ask for the refund of unused AI credit. Tell us who you are and cancel.",
      button: "Cancel now",
    },
    name: "Name",
    email: "Email",
    emailLabel: "Email address",
    emailHint: "The address of your CurlyDots account or order. We send the receipt there.",
    contractNumber: "Contract number",
    contractNumberOptional: "Contract number (optional)",
    contractNumberHint: "From your order confirmation or the billing page. Without it, we find the contract by your name and email.",
    notGiven: "Not given",
    kind: "Type of cancellation",
    ordinary: "Ordinary cancellation",
    extraordinary: "Extraordinary cancellation",
    extraordinaryChoice: "Extraordinary cancellation for good cause",
    reason: "Reason",
    requestedEnd: "End of the contract",
    earliestPossible: "At the earliest possible date",
    onDate: "On a date of my choice",
    declaration: "Declaration",
    withdrawalStatement: "I withdraw from this contract.",
    cancellationStatement: "I cancel this contract.",
    confirmByEmail: {
      title: "One more step: open our email",
      next: "Follow the step in it so that we can end your contract.",
      why: "Anyone can fill in this form, so we check by email that it was you.",
      time: "This time counts, even if you open the email later.",
    },
    review: {
      title: "Our team will reply by email",
      next: "It lists what you sent us.",
      why: "Our team checks your reason and then tells you by email when the contract ends. Until then nothing changes.",
      time: "This time counts.",
    },
    emailSent: "We sent an email to",
    emailNotSent: "We could not send our email yet and keep trying. Please keep this page as your receipt. The email goes to",
    receivedOn: (date: string) => `We received your declaration on ${date}.`,
    noEmail: "No email after a few minutes? Check your spam folder and the address above, or",
    sendAgain: "send the form again",
    failure: `We could not send this right now. Please try again, or email ${SUPPORT_EMAIL}.`,
  },
  de: {
    withdraw: {
      title: "Vertrag hier widerrufen",
      lead: "Verbraucher können einen Kauf bei CurlyDots innerhalb von 14 Tagen widerrufen. Geben Sie an, wer Sie sind, und bestätigen Sie.",
      button: "Widerruf bestätigen",
    },
    cancel: {
      title: "Verträge hier kündigen",
      lead: "Kündigen Sie einen CurlyDots-Tarif oder verlangen Sie die Erstattung von nicht verbrauchtem KI-Guthaben. Geben Sie an, wer Sie sind, und kündigen Sie.",
      button: "Jetzt kündigen",
    },
    name: "Name",
    email: "E-Mail",
    emailLabel: "E-Mail-Adresse",
    emailHint: "Die Adresse Ihres CurlyDots-Kontos oder Ihrer Bestellung. Dorthin senden wir die Eingangsbestätigung.",
    contractNumber: "Vertragsnummer",
    contractNumberOptional: "Vertragsnummer (optional)",
    contractNumberHint: "Aus Ihrer Bestellbestätigung oder der Abrechnungsseite. Ohne sie finden wir den Vertrag über Ihren Namen und Ihre E-Mail-Adresse.",
    notGiven: "Nicht angegeben",
    kind: "Art der Kündigung",
    ordinary: "Ordentliche Kündigung",
    extraordinary: "Außerordentliche Kündigung",
    extraordinaryChoice: "Außerordentliche Kündigung aus wichtigem Grund",
    reason: "Grund",
    requestedEnd: "Vertragsende",
    earliestPossible: "Zum nächstmöglichen Zeitpunkt",
    onDate: "Zu einem Datum meiner Wahl",
    declaration: "Erklärung",
    withdrawalStatement: "Ich widerrufe diesen Vertrag.",
    cancellationStatement: "Ich kündige diesen Vertrag.",
    confirmByEmail: {
      title: "Noch ein Schritt: Öffnen Sie unsere E-Mail",
      next: "Folgen Sie dem Schritt darin, damit wir Ihren Vertrag beenden können.",
      why: "Jeder kann dieses Formular ausfüllen. Deshalb prüfen wir per E-Mail, ob Sie es waren.",
      time: "Dieser Zeitpunkt zählt, auch wenn Sie die E-Mail später öffnen.",
    },
    review: {
      title: "Unser Team antwortet Ihnen per E-Mail",
      next: "Darin steht, was Sie uns gesendet haben.",
      why: "Unser Team prüft Ihren Grund und teilt Ihnen dann per E-Mail mit, wann der Vertrag endet. Bis dahin ändert sich nichts.",
      time: "Dieser Zeitpunkt zählt.",
    },
    emailSent: "Wir haben eine E-Mail gesendet an",
    emailNotSent:
      "Wir konnten unsere E-Mail noch nicht senden und versuchen es weiter. Bitte bewahren Sie diese Seite als Bestätigung auf. Die E-Mail geht an",
    receivedOn: (date: string) => `Ihre Erklärung ist am ${date} bei uns eingegangen.`,
    noEmail: "Nach ein paar Minuten noch keine E-Mail? Prüfen Sie den Spam-Ordner und die Adresse oben, oder",
    sendAgain: "senden Sie das Formular erneut",
    failure: `Das hat gerade nicht geklappt. Bitte versuchen Sie es erneut oder schreiben Sie an ${SUPPORT_EMAIL}.`,
  },
}

const route = useRoute()
const locale = ref<Locale>(pickLocale(route.query.lang, browserLanguages()))
const text = computed(() => texts[locale.value])
const copy = computed(() => text.value[props.type])

const form = reactive<Required<ContractDeclarationForm>>({
  name: "",
  contract_number: typeof route.query.contract === "string" ? route.query.contract : "",
  email: "",
  locale: locale.value,
  cancellation_kind: "ordinary",
  reason: "",
  requested_effective_date: "",
})
const endChoice = ref<"earliest" | "date">("earliest")
const today = new Date().toLocaleDateString("sv-SE")

const errors = ref<Record<string, string[]>>({})
const failure = ref<string | null>(null)
const submitting = ref(false)
const receipt = ref<ContractDeclarationIntakeData | null>(null)
const submitted = ref<ContractDeclarationForm>({ ...form })
const heading = ref<HTMLElement | null>(null)

/**
 * What happens next, from what was sent alone: a person judges an extraordinary
 * cancellation, everything else continues in the email. The page
 * never knows whether a contract was found.
 */
const sentText = computed(() => {
  if (!receipt.value) {
    return null
  }
  return submitted.value.cancellation_kind === "extraordinary" ? text.value.review : text.value.confirmByEmail
})

/**
 * The fields that apply: a withdrawal has no kind, reason or end date, and an
 * ordinary cancellation no reason.
 */
const payload = (): ContractDeclarationForm => {
  const base = { name: form.name, contract_number: form.contract_number, email: form.email, locale: locale.value }
  if (props.type === "withdraw") {
    return base
  }
  return {
    ...base,
    cancellation_kind: form.cancellation_kind,
    ...(form.cancellation_kind === "extraordinary" ? { reason: form.reason } : {}),
    ...(endChoice.value === "date" ? { requested_effective_date: form.requested_effective_date } : {}),
  }
}

const submit = async () => {
  submitting.value = true
  errors.value = {}
  failure.value = null
  try {
    const sent = payload()
    receipt.value = await declareContract(props.type, sent)
    submitted.value = sent
    await nextTick()
    heading.value?.focus()
  } catch (error) {
    if (isApiError(error) && error.data?.errors) {
      errors.value = error.data.errors
    } else {
      failure.value = text.value.failure
    }
  } finally {
    submitting.value = false
  }
}
</script>

<style scoped>
.declaration {
  width: min(34rem, 100%);
  padding: 2rem;
  border: 1px solid var(--p-content-border-color);
  background: var(--p-surface-900);
  border-radius: var(--p-content-border-radius);
}
.heading {
  margin-bottom: 0.75rem;
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem 1rem;
  align-items: center;
  justify-content: space-between;
}
h1 { flex: 1 1 12rem; margin: 0; font-size: 1.375rem; font-weight: 500; outline: none; }
.lead { margin: 0 0 0.4rem; color: var(--p-text-muted-color); line-height: 1.5; }
form { display: grid; gap: 1.1rem; }
.field { display: grid; gap: 0.4rem; }
fieldset { margin: 0; padding: 0; border: 0; }
label, legend { font-size: 0.9375rem; font-weight: 500; }
legend { margin-bottom: 0.4rem; padding: 0; }
.choice { display: flex; gap: 0.6rem; align-items: center; font-weight: 400; cursor: pointer; }
.hint { color: var(--p-text-muted-color); }
.error-text { color: var(--danger); }
form > :deep(.p-button) { justify-self: start; }
.receipt p { margin: 0 0 0.75rem; line-height: 1.5; }
.again {
  padding: 0;
  border: 0;
  background: none;
  color: var(--p-text-color);
  font: inherit;
  text-decoration: underline;
  cursor: pointer;
}
.receipt dl {
  display: grid;
  grid-template-columns: 10rem 1fr;
  gap: 0.4rem 1rem;
  margin: 0 0 1rem;
  font-size: 0.9375rem;
}
.receipt dt { color: var(--p-text-muted-color); }
.receipt dd { margin: 0; }
.reason { white-space: pre-line; }
@media (width < 520px) {
  .receipt dl { grid-template-columns: 1fr; gap: 0.1rem; }
  .receipt dd { margin-bottom: 0.5rem; }
}
</style>
