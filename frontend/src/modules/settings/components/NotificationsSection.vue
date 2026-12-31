<template>
  <section class="page-section split" aria-labelledby="notifications">
    <h2 id="notifications">Notifications</h2>
    <div>
      <div class="option">
        <ToggleSwitch
          input-id="translation-qa-emails"
          :model-value="authStore.user?.translation_qa_emails ?? false"
          :disabled="isSaving"
          aria-describedby="translation-qa-emails-description"
          @update:model-value="save"
        />
        <div>
          <label for="translation-qa-emails">New translation errors and warnings</label>
          <p id="translation-qa-emails-description">
            At most one email in 24 hours for all your teams and projects, and only when there is something new.
          </p>
        </div>
      </div>
      <Message v-if="error" severity="error" :closable="false" class="error">{{ error }}</Message>
    </div>
  </section>
</template>

<script setup lang="ts">
import { ref } from "vue"
import Message from "primevue/message"
import ToggleSwitch from "primevue/toggleswitch"
import useAuthStore from "../../auth/stores/auth"
import { updateNotifications } from "../api/profileSettings"

const authStore = useAuthStore()
const isSaving = ref(false)
const error = ref("")

const save = async (isEnabled: boolean): Promise<void> => {
  error.value = ""
  isSaving.value = true

  try {
    const response = await updateNotifications(isEnabled)
    authStore.user = response.data
  } catch {
    error.value = "Unable to save your notification settings right now."
  } finally {
    isSaving.value = false
  }
}
</script>

<style scoped>
.option {
  display: flex;
  align-items: flex-start;
  gap: 0.875rem;
}

.option :deep(.p-toggleswitch) {
  flex: none;
}

label {
  font-weight: 500;
}

p {
  margin: 0.25rem 0 0;
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}

.error {
  margin-top: 1rem;
}
</style>
