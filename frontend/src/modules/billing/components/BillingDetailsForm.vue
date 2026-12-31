<template>
  <form class="details" aria-label="Invoice details" novalidate @submit.prevent="save">
    <fieldset :aria-describedby="errors.buyer ? `${id}-buyer-error` : undefined">
      <legend>I’m buying as</legend>
      <div class="choices">
        <label v-for="option in buyers" :key="option.value" class="choice" :class="{ selected: buyer === option.value }">
          <RadioButton
            v-model="buyer"
            :input-id="`${id}-${option.value}`"
            :name="`${id}-buyer`"
            :value="option.value"
            :disabled="locked"
            :invalid="Boolean(errors.buyer)"
            required
            @update:model-value="errors = {}"
          />
          <span>{{ option.label }}</span>
        </label>
      </div>
      <p v-if="errors.buyer" :id="`${id}-buyer-error`" class="error" role="alert">{{ errors.buyer }}</p>
    </fieldset>

    <div v-if="showsCountry || buyer === 'company'" class="fields">
      <div v-if="showsCountry" class="field">
        <label :for="`${id}-country`">Country</label>
        <Select
          v-model="country"
          :label-id="`${id}-country`"
          :options="countries"
          option-label="name"
          option-value="code"
          :disabled="locked"
          filter
          auto-filter-focus
          reset-filter-on-hide
        />
      </div>
      <template v-if="buyer === 'company'">
        <div class="field">
          <label :for="`${id}-name`">Company name</label>
          <InputText
            :id="`${id}-name`"
            v-model="companyName"
            :disabled="locked"
            :invalid="Boolean(errors.name)"
            :aria-invalid="Boolean(errors.name)"
            :aria-describedby="errors.name ? `${id}-name-error` : undefined"
            name="company_name"
            autocomplete="organization"
            maxlength="255"
            required
            @update:model-value="errors = {}"
          />
          <p v-if="errors.name" :id="`${id}-name-error`" class="error" role="alert">{{ errors.name }}</p>
        </div>
        <div class="field">
          <label :for="`${id}-vat`">VAT ID <small>optional</small></label>
          <InputText
            :id="`${id}-vat`"
            v-model="vatId"
            :disabled="locked"
            name="vat_id"
            autocapitalize="characters"
            autocorrect="off"
            spellcheck="false"
            placeholder="DE123456789"
            maxlength="32"
            @update:model-value="errors = {}"
          />
        </div>
      </template>
    </div>

    <p v-if="errors.save" class="error" role="alert">{{ errors.save }}</p>
    <div class="actions">
      <Button type="submit" :label="chosen ? 'Save invoice details' : 'Save and continue'" :severity="chosen ? 'secondary' : undefined" :loading="saving" :disabled="locked || isUnchanged" />
      <span role="status">{{ savedOnce && isUnchanged ? "Saved" : "" }}</span>
    </div>
  </form>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import InputText from "primevue/inputtext"
import RadioButton from "primevue/radiobutton"
import Select from "primevue/select"
import { computed, nextTick, ref, useId, watch } from "vue"
import type { BillingDetailsData } from "../../../types/generated"
import { billingErrorMessage, updateBillingDetails } from "../api/billing"
import type { BuyerDetails } from "../api/billing"
import { countryOptions, guessCountry } from "../logic/tax"

const props = defineProps<{
  teamSlug: string
  current: BuyerDetails
  /** Whether the owner already saved who they buy as. */
  chosen: boolean
  /** During a plan, the country comes from the address at Stripe. */
  showsCountry: boolean
  disabled: boolean
}>()
const emit = defineEmits<{
  saved: [details: BillingDetailsData]
}>()

const id = useId()
const countries = countryOptions()
const buyers = [
  { value: "individual", label: "Individual" },
  { value: "company", label: "Company" },
] as const

const buyer = ref<"individual" | "company" | null>(null)
const companyName = ref("")
const vatId = ref("")
const country = ref<string | null>(null)
// One getter per value, so reloading the same details keeps what the owner is typing.
watch(
  [() => props.current.company_name, () => props.current.vat_id, () => props.current.country, () => props.chosen],
  ([name, vat, code, chosen]) => {
    if (name || vat) {
      buyer.value = "company"
    } else if (chosen) {
      buyer.value = "individual"
    }
    companyName.value = name
    vatId.value = vat
    country.value = code ?? (props.showsCountry ? guessCountry() : null)
  },
  { immediate: true },
)

const draft = computed<BuyerDetails>(() => ({
  company_name: buyer.value === "company" ? companyName.value.trim() : "",
  vat_id: buyer.value === "company" ? vatId.value.trim() : "",
  country: country.value,
}))
const isUnchanged = computed(
  () =>
    props.chosen &&
    (buyer.value === "company") === Boolean(props.current.company_name || props.current.vat_id) &&
    draft.value.company_name === props.current.company_name &&
    draft.value.vat_id === props.current.vat_id &&
    draft.value.country === props.current.country,
)

const saving = ref(false)
const savedOnce = ref(false)
const errors = ref<{ buyer?: string; name?: string; save?: string }>({})
const locked = computed(() => props.disabled || saving.value)

const focus = async (field: string) => {
  await nextTick()
  document.querySelector<HTMLElement>(`#${CSS.escape(`${id}-${field}`)}`)?.focus()
}

const save = async () => {
  if (locked.value) {
    return
  }
  if (!buyer.value) {
    errors.value = { buyer: "Select individual or company." }
    await focus("individual")
    return
  }
  if (buyer.value === "company" && !draft.value.company_name) {
    errors.value = { name: "Enter the company name." }
    await focus("name")
    return
  }
  saving.value = true
  errors.value = {}
  try {
    emit("saved", await updateBillingDetails(props.teamSlug, draft.value))
    savedOnce.value = true
  } catch (error) {
    errors.value = { save: billingErrorMessage(error, "Could not save the invoice details. Please try again.") }
  } finally {
    saving.value = false
  }
}
</script>

<style scoped>
.details {
  display: grid;
  gap: 1.5rem;
  padding: 2rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
}
fieldset {
  min-width: 0;
  margin: 0;
  padding: 0;
  border: 0;
}
legend {
  margin-bottom: 0.5rem;
  padding: 0;
  font-size: 0.9375rem;
}
.choices {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.75rem;
  max-width: 32rem;
}
.choice {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  min-height: 3rem;
  padding: 0 1rem;
  border: 1px solid var(--p-surface-600);
  border-radius: var(--p-content-border-radius);
  cursor: pointer;
}
.choice:hover { border-color: var(--p-surface-500); }
.choice.selected { border-color: var(--p-primary-color); }
.fields {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  align-items: start;
  gap: 1rem;
  max-width: 64rem;
}
.field {
  display: grid;
  gap: 0.35rem;
  font-size: 0.9375rem;
}
.field :deep(:is(.p-select, .p-inputtext)) { height: 2.75rem; }
small { color: var(--p-text-muted-color); }
.actions {
  display: flex;
  align-items: center;
  gap: 1rem;
}
.error {
  margin: 0;
  font-size: 0.9375rem;
  color: var(--danger);
}
fieldset .error { margin-top: 0.5rem; }
@media (max-width: 768px) {
  .fields { grid-template-columns: minmax(0, 1fr); }
}
</style>
