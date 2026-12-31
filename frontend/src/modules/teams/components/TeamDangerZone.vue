<template>
  <div>
    <div v-if="!isOwner" class="danger-card">
      <h2>Leave this team</h2>
      <p>You lose access to all of its projects, and tokens you created for this team stop working.</p>
      <Button label="Leave team" icon="pi pi-sign-out" severity="danger" outlined @click="isLeaveVisible = true" />
    </div>

    <div v-else class="danger-card">
      <h2>Delete this team</h2>
      <ul>
        <li>All projects with their translations, glossaries, settings and published CDN files are deleted.</li>
        <li>All members lose access, open invitations expire, and CLI and API tokens for this team stop working.</li>
        <li v-if="billingEnabled">Free AI credit is lost. Contracts and invoices are kept as the law requires.</li>
      </ul>

      <p v-if="isChecking" role="status">Checking whether the team can be deleted…</p>
      <Message v-else-if="!readiness" severity="error" :closable="false">
        Could not check whether the team can be deleted.
      </Message>
      <Message v-else-if="!readiness.can_delete" severity="warn" :closable="false">
        <strong>This team cannot be deleted yet.</strong>
        <ul class="blockers">
          <li v-for="blocker in readiness.blockers" :key="blocker.code">
            {{ blocker.message }}
            <RouterLink v-if="blocker.page" :to="`/t/${team.slug}/${blocker.page}`">
              {{ blocker.page === "billing" ? "Open billing" : "Open AI key" }}
            </RouterLink>
          </li>
        </ul>
      </Message>

      <div class="row">
        <Button
          label="Delete team"
          icon="pi pi-trash"
          severity="danger"
          outlined
          :disabled="isChecking || !readiness?.can_delete"
          @click="isDeleteVisible = true"
        />
        <Button
          v-if="!isChecking && !readiness?.can_delete"
          label="Check again"
          severity="secondary"
          text
          @click="refetch()"
        />
      </div>
    </div>

    <LeaveTeamDialog v-model:visible="isLeaveVisible" :team-slug="team.slug" :team-name="team.name" />
    <DeleteTeamDialog v-model:visible="isDeleteVisible" :team="team" @failed="refetch()" />
  </div>
</template>

<script setup lang="ts">
import { useQuery } from "@tanstack/vue-query"
import Button from "primevue/button"
import Message from "primevue/message"
import { computed, ref } from "vue"

import useAuthStore from "../../auth/stores/auth"
import { fetchTeamDeletionReadiness } from "../api/teams"
import type { Team } from "../types"
import DeleteTeamDialog from "./DeleteTeamDialog.vue"
import LeaveTeamDialog from "./LeaveTeamDialog.vue"

const props = defineProps<{ team: Team }>()

const authStore = useAuthStore()

const isOwner = computed(() => props.team.role === "owner")
const billingEnabled = computed(() => authStore.user?.billing_enabled === true)
const isLeaveVisible = ref(false)
const isDeleteVisible = ref(false)

const {
  data: readiness,
  isFetching: isChecking,
  refetch,
} = useQuery({
  queryKey: computed(() => ["team-deletion", props.team.slug]),
  queryFn: ({ signal }) => fetchTeamDeletionReadiness(props.team.slug, signal),
  enabled: isOwner,
  staleTime: 0,
  gcTime: 0,
  refetchOnWindowFocus: false,
})
</script>

<style scoped>
.row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.75rem;
}
.danger-card {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 1rem;
  padding: 1.5rem;
  border: 1px solid color-mix(in srgb, var(--danger) 45%, transparent);
  border-radius: var(--p-content-border-radius);
  background: color-mix(in srgb, var(--danger) 6%, transparent);
}
h2 {
  margin: 0;
  font-size: 1.0625rem;
  font-weight: 600;
  color: var(--danger);
}
.danger-card > p,
.danger-card > ul {
  margin: 0;
  color: var(--p-text-muted-color);
}
.danger-card > ul,
.blockers {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
  padding-left: 1.25rem;
}
.blockers {
  margin: 0.5rem 0 0;
}
.blockers a {
  color: inherit;
  white-space: nowrap;
}
</style>
