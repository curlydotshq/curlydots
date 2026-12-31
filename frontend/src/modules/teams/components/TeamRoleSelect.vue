<template>
  <div class="field">
    <label :id="labelId" :for="props.id">Role</label>
    <Select
      :label-id="props.id"
      :aria-labelledby="labelId"
      :pt="{ label: { 'aria-describedby': describedBy } }"
      :model-value="props.modelValue"
      :options="roleOptions"
      option-label="label"
      option-value="value"
      class="w-full"
      :autofocus="props.autofocus"
      @update:model-value="emit('update:modelValue', $event)"
    >
      <template #value="{ value }">
        <div v-if="value" class="descriptive-select-value">
          <span>{{ getAssignableRoleOption(value).label }}</span>
        </div>
      </template>
      <template #option="{ option }">
        <div class="descriptive-select-option">
          <span>{{ option.label }}</span>
          <small>{{ option.description }}</small>
        </div>
      </template>
    </Select>
    <small :id="hintId" class="hint-text">{{ selectedOption.description }}</small>
    <small :id="ownerNoteId" class="hint-text">{{ ownerOnlyNote }}</small>
  </div>
</template>

<script setup lang="ts">
import Select from "primevue/select"
import { computed } from "vue"

import type { AssignableTeamRole } from "../logic/roles"
import { getAssignableRoleOption, getAssignableRoleOptions, getOwnerOnlyNote } from "../logic/roles"

interface Props {
  id: string
  modelValue: AssignableTeamRole
  billingEnabled?: boolean
  autofocus?: boolean
}

const props = withDefaults(defineProps<Props>(), {
  billingEnabled: false,
  autofocus: false,
})

const emit = defineEmits<(event: "update:modelValue", value: AssignableTeamRole) => void>()

const roleOptions = getAssignableRoleOptions()
const labelId = computed(() => `${props.id}-label`)
const hintId = computed(() => `${props.id}-hint`)
const ownerNoteId = computed(() => `${props.id}-owner-note`)
const describedBy = computed(() => `${hintId.value} ${ownerNoteId.value}`)
const selectedOption = computed(() => getAssignableRoleOption(props.modelValue))
const ownerOnlyNote = computed(() => getOwnerOnlyNote(props.billingEnabled))
</script>

<style scoped>
.field {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin-bottom: 1rem;
}

.field label {
  font-weight: 500;
  font-size: 0.9375rem;
}

.w-full {
  width: 100%;
}

.hint-text {
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
  line-height: 1.45;
}

.descriptive-select-option {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  max-width: min(25rem, calc(100vw - 4rem));
}

.descriptive-select-option small {
  color: var(--p-text-muted-color);
  font-size: 0.75rem;
  line-height: 1.4;
  white-space: normal;
  overflow-wrap: break-word;
}

.descriptive-select-value {
  display: flex;
  align-items: center;
  min-height: 1.25rem;
}
</style>
