<template>
  <Dialog
    :visible="translationKey !== null"
    modal
    header="Delete translation key"
    :closable="!pending"
    :dismissable-mask="!pending"
    :close-on-escape="!pending"
    :style="{ width: '30rem', maxWidth: '95vw' }"
    @update:visible="(visible) => { if (!visible && !pending) emit('cancel') }"
  >
    <p v-if="shown">
      Delete <code class="key-name" dir="auto">{{ shown.key }}</code>? This permanently removes all translations, version
      history, and QA findings for this key and refreshes CDN exports. If the key is still present in your repository,
      the next sync or CLI upload will recreate it.
    </p>
    <template #footer>
      <Button type="button" label="Cancel" severity="secondary" text :disabled="pending" @click="emit('cancel')" />
      <Button type="button" label="Delete key" severity="danger" :loading="pending" @click="emit('confirm')" />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import { ref, watch } from "vue"

interface DeletableKey {
  id: string
  key: string
}

const props = defineProps<{
  translationKey: DeletableKey | null
  pending: boolean
}>()
const emit = defineEmits<{
  cancel: []
  confirm: []
}>()

/** Keeps the key label visible while the dialog fades out. */
const shown = ref<DeletableKey | null>(null)
watch(
  () => props.translationKey,
  (value) => {
    shown.value = value ?? shown.value
  },
)
</script>

<style scoped>
p {
  margin: 0;
  line-height: 1.5;
}

.key-name {
  font-family: var(--font-mono);
  font-weight: 600;
  overflow-wrap: anywhere;
}
</style>
