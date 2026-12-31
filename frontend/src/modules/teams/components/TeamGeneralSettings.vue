<template>
  <div class="fields">
    <form class="field" @submit.prevent="rename">
      <label for="team-name">Team name</label>
      <div class="row">
        <InputText
          id="team-name"
          v-model="draftName"
          :maxlength="255"
          :disabled="!isOwner || isRenaming"
          :invalid="Boolean(renameError)"
          :aria-describedby="renameError ? 'team-name-error' : 'team-name-hint'"
          autocomplete="off"
          @update:model-value="renameError = ''"
        />
        <Button v-if="isOwner" type="submit" label="Save name" :loading="isRenaming" :disabled="!canRename" />
      </div>
      <small v-if="renameError" id="team-name-error" class="error-text" role="alert">{{ renameError }}</small>
      <small v-else id="team-name-hint" class="hint-text">
        {{ isOwner ? "Renaming does not change any URLs." : "Only the team owner can rename the team." }}
      </small>
    </form>
    <div class="field">
      <label for="team-slug">Team slug</label>
      <InputText id="team-slug" :model-value="team.slug" readonly class="mono" aria-describedby="team-slug-hint" />
      <small id="team-slug-hint" class="hint-text">
        Used in URLs and by the CLI (<code>--team</code>). It is permanent, so existing links and scripts keep
        working.
      </small>
    </div>
  </div>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import InputText from "primevue/inputtext"
import { useToast } from "primevue/usetoast"
import { computed, ref, watch } from "vue"

import { isApiError } from "../../../api"
import { canSaveProjectName, normalizeProjectName } from "../../projects/logic/lifecycle"
import useTeamsStore from "../stores/teams"
import type { Team } from "../types"

const props = defineProps<{ team: Team }>()

const toast = useToast()
const teamsStore = useTeamsStore()

const isOwner = computed(() => props.team.role === "owner")
const draftName = ref("")
const isRenaming = ref(false)
const renameError = ref("")

watch(
  () => props.team.name,
  (name) => {
    draftName.value = name
  },
  { immediate: true },
)

const canRename = computed(() =>
  canSaveProjectName({
    draft: draftName.value,
    currentName: props.team.name,
    canManage: isOwner.value,
    saving: isRenaming.value,
  }),
)

const rename = async (): Promise<void> => {
  if (!canRename.value) {
    return
  }
  isRenaming.value = true
  renameError.value = ""
  try {
    await teamsStore.renameTeam(props.team.slug, normalizeProjectName(draftName.value))
    toast.add({ summary: "Team renamed", severity: "success", life: 3500 })
  } catch (error) {
    const body = isApiError(error) ? error.data : undefined
    renameError.value = body?.errors?.name?.[0] ?? body?.message ?? "Failed to rename the team."
  } finally {
    isRenaming.value = false
  }
}
</script>

<style scoped>
.fields {
  display: flex;
  flex-direction: column;
  gap: 2.5rem;
}
.field {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}
.field label {
  font-weight: 500;
}
.row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.75rem;
}
.row .p-inputtext {
  flex: 1 1 14rem;
}
.mono,
code {
  font-family: var(--font-mono);
}
.hint-text {
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
}
.error-text {
  color: var(--danger);
  font-size: 0.8125rem;
}
</style>
