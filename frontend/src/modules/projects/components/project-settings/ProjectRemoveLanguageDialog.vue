<template>
  <Dialog
    :visible="visible"
    modal
    header="Remove language"
    :style="{ width: '28rem', maxWidth: '95vw' }"
    @update:visible="emit('update:visible', $event)"
  >
    <p class="dialog-description">
      Remove
      <strong>
        <LanguageTokenLabel v-if="language" :token="language" :languageNames="languageNames" />
      </strong>
      from translated languages?
    </p>

    <template #footer>
      <Button type="button" label="Cancel" severity="secondary" text @click="emit('update:visible', false)" />
      <Button type="button" label="Remove" severity="danger" @click="emit('confirm')" />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import LanguageTokenLabel from "../../../../components/LanguageTokenLabel.vue"

interface Props {
  visible: boolean
  language: string | null
  languageNames: Record<string, string>
}

interface Emits {
  (event: "update:visible", value: boolean): void
  (event: "confirm"): void
}

defineProps<Props>()
const emit = defineEmits<Emits>()
</script>

<style scoped>
.dialog-description {
  color: var(--p-text-muted-color);
  font-size: 0.9375rem;
  line-height: 1.4;
  margin: 0;
}
</style>
