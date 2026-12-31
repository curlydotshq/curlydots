<template>
  <Dialog
    :visible="props.visible"
    modal
    header="Create Team"
    :style="{ width: '25rem' }"
    @update:visible="emit('update:visible', $event)"
  >
    <form @submit.prevent="handleSubmit">
      <Message v-if="errorMessage" severity="error" :closable="false" class="error-message">
        {{ errorMessage }}
      </Message>

      <div class="field">
        <label for="team-name">Team Name</label>
        <InputText id="team-name" v-model="name" placeholder="Enter team name" class="w-full" autofocus />
      </div>

      <p class="description">Create a new team to organize your projects and collaborate with others.</p>

      <div class="dialog-footer">
        <Button type="button" label="Cancel" severity="secondary" text @click="closeModal" />
        <Button
          type="submit"
          :label="isSubmitting ? 'Creating...' : 'Create Team'"
          :loading="isSubmitting"
          :disabled="isSubmitting"
        />
      </div>
    </form>
  </Dialog>
</template>

<script setup lang="ts">
import { isApiError } from "../../../api"
import { useQueryClient } from '@tanstack/vue-query'
import { useToast } from 'primevue/usetoast'
import { ref, watch } from 'vue'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Button from 'primevue/button'
import Message from 'primevue/message'
import useTeamsStore from '../stores/teams'

interface Props {
  visible: boolean
}

interface Emits {
  (event: 'update:visible', value: boolean): void
  (event: 'created', teamSlug: string): void
}

const props = defineProps<Props>()
const emit = defineEmits<Emits>()

const toast = useToast()
const queryClient = useQueryClient()
const teamsStore = useTeamsStore()

const name = ref('')
const isSubmitting = ref(false)
const errorMessage = ref<string | undefined>(undefined)

// Reset form when dialog opens/closes
watch(() => props.visible, (visible) => {
  if (visible) {
    name.value = ''
    errorMessage.value = undefined
  }
})

const closeModal = () => {
  emit('update:visible', false)
}

const handleSubmit = async () => {
  if (!name.value.trim()) {
    errorMessage.value = 'Team name is required.'
    return
  }

  isSubmitting.value = true
  errorMessage.value = undefined

  try {
    const team = await teamsStore.createTeam(name.value.trim())
    void queryClient.invalidateQueries({ queryKey: ['starter-credit'] })
    toast.add({ severity: 'success', summary: 'Team created', detail: team.name, life: 3500 })
    emit('created', team.slug)
    closeModal()
  } catch (error) {
    if (isApiError(error)) {
      const data = error.data ?? {}

      errorMessage.value = data.message || data.errors?.name?.[0] || 'Failed to create team.'
    } else {
      errorMessage.value = 'Failed to create team. Please try again.'
    }
  } finally {
    isSubmitting.value = false
  }
}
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
