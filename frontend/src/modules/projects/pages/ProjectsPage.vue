<template>
  <AppPage title="Projects">
    <template #actions>
      <Button label="Add Project" :disabled="projectsStore.isLoading" icon="pi pi-plus" @click="showCreateModal = true" />
    </template>

    <!-- Loading State -->
    <div v-if="projectsStore.isLoading" class="page-state">
      <ProgressSpinner />
    </div>

    <!-- Error State -->
    <div v-else-if="projectsStore.error" class="page-state" role="alert">
      <p>{{ projectsStore.error }}</p>
      <Button label="Retry" severity="secondary" @click="projectsStore.fetchProjects(teamSlug)" />
    </div>

    <!-- Empty State -->
    <EmptyState
      v-else-if="projectsStore.projects.length === 0"
      illustration="projects"
      title="No projects yet"
      description="Create a project to manage translations for this team."
    >
      <template #details><StarterCreditSteps :team-slug="teamSlug" /></template>
      <Button label="Create project" icon="pi pi-plus" @click="showCreateModal = true" />
    </EmptyState>

    <!-- Projects List -->
    <div v-else class="row-list">
      <router-link
        v-for="project in projectsStore.projects"
        :key="project.id"
        :to="`/t/${teamSlug}/p/${project.slug}/translations`"
      >
        <div class="main">
          <h3>{{ project.name }}</h3>
          <span class="meta">{{ project.slug }}</span>
        </div>
        <span class="meta">Created {{ formatDate(project.created_at) }}</span>
        <i class="pi pi-angle-right" aria-hidden="true" />
      </router-link>
    </div>

    <!-- Create Project Modal -->
    <CreateProjectModal v-model:visible="showCreateModal" :team-slug="teamSlug" @created="handleProjectCreated" />
  </AppPage>
</template>

<script setup lang="ts">
import AppPage from '../../../components/AppPage.vue'
import EmptyState from "../../../components/EmptyState.vue"
import { ref, computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Button from 'primevue/button'
import ProgressSpinner from 'primevue/progressspinner'
import StarterCreditSteps from '../../billing/components/StarterCreditSteps.vue'
import CreateProjectModal from '../components/CreateProjectModal.vue'
import useProjectsStore from '../stores/projects'
import { projectTarget } from '../logic/navigation'

const route = useRoute()
const projectsStore = useProjectsStore()

const showCreateModal = ref(false)

const router = useRouter()
const teamSlug = computed(() => route.params.teamSlug as string)
const handleProjectCreated = (slug: string) => router.push(projectTarget(null, teamSlug.value, slug))

const formatDate = (dateString: string) => new Date(dateString).toLocaleDateString()
</script>
