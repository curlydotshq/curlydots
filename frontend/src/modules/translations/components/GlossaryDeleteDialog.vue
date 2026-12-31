<template>
  <Dialog
    :visible="entry !== null"
    modal
    header="Delete glossary entry"
    :style="{ width: '28rem', maxWidth: '95vw' }"
    @update:visible="emit('cancel')"
  >
    <p v-if="shown">
      Delete <strong dir="auto">{{ shown.term }}</strong> for <LanguageTokenLabel :token="shown.target_language" />? AI
      translations stop using it, and existing translations stay as they are.
      <template v-if="shown.origin === 'generated'">CurlyDots will not suggest it again.</template>
      <template v-else>An earlier generated suggestion for this term does not come back either.</template>
    </p>
    <template #footer>
      <Button type="button" label="Cancel" severity="secondary" text @click="emit('cancel')" />
      <Button type="button" label="Delete" severity="danger" :loading="pending" @click="emit('confirm')" />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import { ref, watch } from "vue"

import LanguageTokenLabel from "../../../components/LanguageTokenLabel.vue"
import type { GlossaryEntryData } from "../../../types/generated"

const props = defineProps<{
  entry: GlossaryEntryData | null
  pending: boolean
}>()
const emit = defineEmits<{
  cancel: []
  confirm: []
}>()

/** Keeps the text while the dialog fades out. */
const shown = ref<GlossaryEntryData | null>(null)
watch(
  () => props.entry,
  (entry) => {
    shown.value = entry ?? shown.value
  },
)
</script>

<style scoped>
p {
  margin: 0;
  line-height: 1.5;
}
</style>
