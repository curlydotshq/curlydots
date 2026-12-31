<template>
  <SettingsPage v-model:section="activeSection" title="Team Settings" :sections="sections">
    <TeamAiKeySettings v-if="activeSection === 'ai-key'" />
    <template v-else-if="team">
      <TeamDangerZone v-if="activeSection === 'danger'" :key="team.id" :team="team" />
      <TeamGeneralSettings v-else :key="team.id" :team="team" />
    </template>
  </SettingsPage>
</template>

<script setup lang="ts">
import { computed } from "vue"
import { useRoute, useRouter } from "vue-router"

import SettingsPage from "../../../components/SettingsPage.vue"
import TeamAiKeySettings from "../components/TeamAiKeySettings.vue"
import TeamDangerZone from "../components/TeamDangerZone.vue"
import TeamGeneralSettings from "../components/TeamGeneralSettings.vue"
import useTeamsStore from "../stores/teams"

const sections = [
  { id: "general", label: "General", icon: "pi-cog" },
  { id: "ai-key", label: "Bring your own key", icon: "pi-key" },
  { id: "danger", label: "Danger Zone", icon: "pi-exclamation-triangle", isDanger: true },
] as const
type Section = (typeof sections)[number]["id"]

const route = useRoute()
const router = useRouter()
const teamsStore = useTeamsStore()

const team = computed(() => teamsStore.teams.find(({ slug }) => slug === route.params.teamSlug))

/** The section is part of the URL, so alerts can link straight to the one they are about. */
const activeSection = computed<Section>({
  get: () => sections.find(({ id }) => id === route.query.section)?.id ?? "general",
  set: (id) =>
    void router.replace({
      name: "team-settings",
      params: { teamSlug: route.params.teamSlug },
      query: id === "general" ? {} : { section: id },
    }),
})
</script>
