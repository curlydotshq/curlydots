<template>
  <Dialog
    :visible="visible"
    modal
    header="Delete stored GitHub token"
    :closable="!loading"
    :style="{ width: '30rem', maxWidth: '95vw' }"
    @update:visible="emit('update:visible', $event)"
  >
    <p class="dialog-description">
      Delete the stored GitHub access token? Automatic pull request creation will stop until you save a new token. This
      action cannot be undone.
    </p>

    <template #footer>
      <Button
        type="button"
        label="Cancel"
        severity="secondary"
        text
        :disabled="loading"
        @click="emit('update:visible', false)"
      />
      <Button
        type="button"
        label="Delete token"
        severity="danger"
        :loading="loading"
        :disabled="loading"
        @click="emit('confirm')"
      />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Dialog from "primevue/dialog"

interface Props {
  visible: boolean
  loading?: boolean
}

interface Emits {
  (event: "update:visible", value: boolean): void
  (event: "confirm"): void
}

withDefaults(defineProps<Props>(), {
  loading: false,
})
const emit = defineEmits<Emits>()
</script>

<style scoped>
.dialog-description {
  color: var(--p-text-muted-color, #667085);
  font-size: 0.875rem;
  line-height: 1.4;
  margin: 0;
}
</style>
