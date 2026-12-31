<template>
  <section class="danger-zone" aria-labelledby="project-danger-zone-heading">
    <div class="danger-card">
      <div class="danger-header">
        <h2 id="project-danger-zone-heading">Delete this project</h2>
        <p class="danger-description">
          Permanently delete <strong>{{ projectName }}</strong> and all of its translation data. This action cannot be
          undone.
        </p>
      </div>

      <ul class="danger-impact">
        <li>All translation keys, translation values, and sync run history will be permanently removed.</li>
        <li>All QA findings, translation questions, and glossary entries will be permanently removed.</li>
        <li>Stored GitHub access tokens, webhook secrets, and project-scoped CLI tokens will be revoked and deleted.</li>
        <li>All published CDN translation files for this project will be removed from storage.</li>
        <li>Team AI usage and billing history will be retained without a project association.</li>
      </ul>

      <div v-if="canManage" class="danger-actions">
        <Button
          type="button"
          label="Delete project"
          icon="pi pi-trash"
          severity="danger"
          outlined
          :disabled="deleting"
          @click="emit('request-delete')"
        />
      </div>
      <Message v-else severity="info" :closable="false">
        Only team owners and admins can delete a project.
      </Message>
    </div>
  </section>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Message from "primevue/message"

interface Props {
  projectName: string
  canManage: boolean
  deleting?: boolean
}

withDefaults(defineProps<Props>(), {
  deleting: false,
})

const emit = defineEmits<(event: "request-delete") => void>()
</script>

<style scoped>
.danger-zone {
  display: flex;
  flex-direction: column;
}
.danger-card {
  display: flex;
  flex-direction: column;
  gap: 1.25rem;
  padding: 1.5rem;
  border: 1px solid color-mix(in srgb, var(--danger) 45%, transparent);
  border-radius: var(--p-content-border-radius);
  background: color-mix(in srgb, var(--danger) 6%, transparent);
}
.danger-header {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}
.danger-header h2 {
  margin: 0;
  font-size: 1.0625rem;
  font-weight: 600;
  color: var(--danger);
}
.danger-description {
  margin: 0;
  color: var(--p-text-muted-color);
  font-size: 0.9375rem;
}
.danger-impact {
  margin: 0;
  padding-left: 1.25rem;
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}
.danger-actions {
  display: flex;
  justify-content: flex-start;
}
</style>
