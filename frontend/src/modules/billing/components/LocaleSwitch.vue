<template>
  <SelectButton
    :model-value="modelValue"
    :options="options"
    option-label="label"
    option-value="value"
    :allow-empty="false"
    aria-label="Language / Sprache"
    size="small"
    @update:model-value="(value: Locale) => emit('update:modelValue', value)"
  />
</template>

<script setup lang="ts">
import SelectButton from "primevue/selectbutton"
import type { Locale } from "../logic/locale"

defineProps<{ modelValue: Locale }>()
const emit = defineEmits<{ "update:modelValue": [locale: Locale] }>()

const options: { label: string; value: Locale }[] = [
  { label: "English", value: "en" },
  { label: "Deutsch", value: "de" },
]
</script>
