<template>
  <AppPage title="Teams">
    <template #actions>
      <Button label="Add Team" icon="pi pi-plus" @click="showCreateModal = true" />
    </template>

    <!-- Loading State -->
    <div v-if="teamsStore.isLoading" class="page-state">
      <ProgressSpinner />
    </div>

    <!-- Error State -->
    <div v-else-if="teamsStore.error" class="page-state" role="alert">
      <p>{{ teamsStore.error }}</p>
      <Button label="Retry" severity="secondary" @click="teamsStore.fetchTeams()" />
    </div>

    <!-- Empty State -->
    <EmptyState
      v-else-if="teamsStore.teams.length === 0"
      illustration="teams"
      title="No teams yet"
      description="Create a team to share projects with collaborators."
    >
      <template #details><StarterCreditSteps /></template>
      <Button label="Create team" icon="pi pi-plus" @click="showCreateModal = true" />
    </EmptyState>

    <!-- Teams List -->
    <div v-else class="row-list">
      <RouterLink v-for="team in teamsStore.teams" :key="team.id"  :to="`/t/${team.slug}/projects`">
        <div class="main">
          <h3>{{ team.name }}</h3>
          <span class="meta">/t/{{ team.slug }}</span>
        </div>
        <Tag v-if="team.role" :value="team.role" severity="secondary" />
        <span class="meta">Created {{ formatDate(team.created_at) }}</span>
        <i class="pi pi-angle-right" aria-hidden="true" />
      </RouterLink>
    </div>

    <!-- Create Team Modal -->
    <CreateTeamModal v-model:visible="showCreateModal" @created="handleTeamCreated" />
  </AppPage>
</template>

<script setup lang="ts">
import AppPage from '../../../components/AppPage.vue'
import EmptyState from "../../../components/EmptyState.vue"
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import Button from 'primevue/button'
import Tag from 'primevue/tag'
import ProgressSpinner from 'primevue/progressspinner'
import StarterCreditSteps from '../../billing/components/StarterCreditSteps.vue'
import CreateTeamModal from '../components/CreateTeamModal.vue'
import useTeamsStore from '../stores/teams'

const router = useRouter()
const teamsStore = useTeamsStore()

const showCreateModal = ref(false)

const navigateToTeam = (teamSlug: string) => {
  router.push(`/t/${teamSlug}/projects`)
}

const handleTeamCreated = (teamSlug: string) => {
  navigateToTeam(teamSlug)
}

const formatDate = (dateString: string) => new Date(dateString).toLocaleDateString()

</script>
