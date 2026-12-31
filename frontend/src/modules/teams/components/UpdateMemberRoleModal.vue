<template>
  <Dialog
    :visible="props.visible"
    modal
    header="Change role"
    :style="{ width: '30rem' }"
    @update:visible="emit('update:visible', $event)"
  >
    <form @submit.prevent="handleSubmit">
      <Message v-if="props.error" severity="error" :closable="false" class="error-message">
        {{ props.error }}
      </Message>

      <TeamRoleSelect id="member-role" v-model="selectedRole" :billing-enabled="props.billingEnabled" autofocus />

      <p class="description">
        Update the role for
        <strong>{{ props.member?.name }}</strong
        >.
      </p>

      <div class="dialog-footer">
        <Button type="button" label="Cancel" severity="secondary" text @click="closeModal" />
        <Button
          type="submit"
          :label="props.isSubmitting ? 'Saving...' : 'Save changes'"
          :loading="props.isSubmitting"
          :disabled="props.isSubmitting || isUnchanged || props.member === null"
        />
      </div>
    </form>
  </Dialog>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import Message from "primevue/message"
import { computed, ref, watch } from "vue"

import type { AssignableTeamRole } from "../logic/roles"
import type { TeamMember } from "../types"
import TeamRoleSelect from "./TeamRoleSelect.vue"

interface Props {
  visible: boolean
  member: TeamMember | null
  isSubmitting: boolean
  error: string | null
  billingEnabled?: boolean
}

interface Emits {
  (event: "update:visible", value: boolean): void
  (event: "save", role: AssignableTeamRole): void
}

const props = withDefaults(defineProps<Props>(), {
  billingEnabled: false,
})
const emit = defineEmits<Emits>()

const selectedRole = ref<AssignableTeamRole>("member")

const currentRole = computed<AssignableTeamRole>(() => (props.member?.role === "admin" ? "admin" : "member"))

const isUnchanged = computed(() => selectedRole.value === currentRole.value)

watch(
  () => [props.visible, props.member?.id] as const,
  ([visible]) => {
    if (!visible) {
      return
    }

    selectedRole.value = currentRole.value
  },
)

const closeModal = (): void => {
  emit("update:visible", false)
}

const handleSubmit = (): void => {
  if (props.member === null || isUnchanged.value) {
    return
  }

  emit("save", selectedRole.value)
}
</script>

<style scoped>
.description {
  font-size: 0.9375rem;
  color: var(--p-text-muted-color);
  margin-bottom: 1.5rem;
}

.error-message {
  margin-bottom: 1rem;
}

.dialog-footer {
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
}
</style>
