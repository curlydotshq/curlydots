<template>
  <div class="cli-pair-page">
    <Card class="pairing-card">
      <template #title>
        <div class="title-row">
          <span>Approve CLI Pairing</span>
          <div v-if="authStore.user" class="title-user-wrap">
            <Avatar
              v-if="userAvatar"
              :image="userAvatar"
              :alt="userName"
              shape="circle"
              class="user-avatar user-avatar-small"
            />
            <Avatar
              v-else
              :label="userInitials"
              shape="circle"
              class="user-avatar user-avatar-initials user-avatar-small"
            />
            <span class="title-user" :title="userName">{{ userName }}</span>
          </div>
        </div>
      </template>
      <template #content>
        <p class="subtitle">
          A CLI on another device is asking to connect to your account. Approve to grant access to projects in the
          selected team.
        </p>

        <div v-if="!pairingCode" class="missing-code">
          <Message severity="error" :closable="false">
            Pairing code is missing. Please restart the CLI login flow.
          </Message>
        </div>

        <div v-else class="code-panel">
          <span class="code-label">Pairing code</span>
          <div class="code-value">{{ pairingCode }}</div>
        </div>

        <div v-if="status === 'idle' && pairingCode" class="team-scope">
          <label id="pair-team-label" class="team-label">Team</label>
          <Select
            v-model="selectedTeamId"
            :options="availableTeams"
            option-label="name"
            option-value="id"
            :aria-labelledby="'pair-team-label'"
            placeholder="Select a team"
            class="w-full"
            :loading="isLoadingTeams"
            :disabled="isSubmitting || availableTeams.length <= 1 || !hasAvailableTeams"
          />
          <small v-if="availableTeams.length === 1" class="team-helper">
            This pairing will be scoped to {{ availableTeams[0]?.name }}.
          </small>
          <small v-if="!hasAvailableTeams" class="team-error">
            You must belong to at least one team to approve this pairing.
          </small>
        </div>

        <div v-if="status === 'approved'" class="status-message">
          <Message severity="success" :closable="false"> Approved! You can go back to the CLI now. </Message>
        </div>
        <div v-if="status === 'denied'" class="status-message">
          <Message severity="warn" :closable="false">
            Denied. If this was not requested by you contact support.
          </Message>
        </div>
        <div v-if="status === 'expired'" class="status-message">
          <Message severity="warn" :closable="false">
            This pairing request has expired. Please start a new pairing request from the CLI when you are ready.
          </Message>
        </div>
        <div v-if="status === 'invalid'" class="status-message">
          <Message severity="warn" :closable="false">
            This pairing request is no longer active. Please start a new pairing request from the CLI.
          </Message>
        </div>
        <div v-if="status === 'error'" class="status-message">
          <Message severity="error" :closable="false">
            {{ errorMessage ?? "Something went wrong. Please try again." }}
          </Message>
        </div>

        <div v-if="status === 'idle'" class="actions">
          <Button
            label="Approve"
            icon="pi pi-check"
            :loading="isSubmitting && pendingDecision === 'approve'"
            :disabled="isSubmitting || !pairingCode || !selectedTeamId || !hasAvailableTeams || isLoadingTeams"
            @click="submitDecision('approve')"
          />
          <Button
            label="Deny"
            icon="pi pi-times"
            severity="secondary"
            :loading="isSubmitting && pendingDecision === 'deny'"
            :disabled="isSubmitting || !pairingCode"
            @click="submitDecision('deny')"
          />
        </div>
      </template>
    </Card>
  </div>
</template>

<script setup lang="ts">
import Avatar from "primevue/avatar"
import Button from "primevue/button"
import Card from "primevue/card"
import Message from "primevue/message"
import Select from "primevue/select"
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"

import api from "../../../api"
import useAuthStore from "../../auth/stores/auth"
import useTeamsStore from "../../teams"

type PairingStatus = "idle" | "approved" | "denied" | "expired" | "invalid" | "error"
type PairingApiStatus = "pending" | "approved" | "denied" | "expired"

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()
const teamsStore = useTeamsStore()

const status = ref<PairingStatus>("idle")
const errorMessage = ref<string | null>(null)
const isSubmitting = ref(false)
const isLoadingTeams = ref(false)
const pendingDecision = ref<"approve" | "deny" | null>(null)
const selectedTeamId = ref<string | null>(null)
const pollIntervalMs = 3000
let pollTimer: ReturnType<typeof setInterval> | null = null

const availableTeams = computed(() => teamsStore.teams)
const hasAvailableTeams = computed(() => availableTeams.value.length > 0)
const userName = computed(() => authStore.user?.name?.trim() ?? "")
const userAvatar = computed(() => authStore.user?.avatar ?? "")
const userInitials = computed(() => {
  const name = userName.value
  if (name === "") {
    return "?"
  }

  const parts = name.split(/\s+/).filter(Boolean)
  if (parts.length >= 2) {
    const first = parts[0]?.[0] ?? ""
    const last = parts[parts.length - 1]?.[0] ?? ""

    return (first + last).toUpperCase()
  }

  return name.slice(0, 2).toUpperCase()
})

const pairingCode = computed(() => {
  const { code } = route.query
  return typeof code === "string" ? code.toUpperCase() : ""
})

const setDefaultTeamSelection = (): void => {
  if (!hasAvailableTeams.value) {
    selectedTeamId.value = null
    return
  }

  if (availableTeams.value.length === 1) {
    selectedTeamId.value = availableTeams.value[0]?.id ?? null
    return
  }

  const effectiveSlug = teamsStore.effectiveTeamSlug
  const currentTeam = availableTeams.value.find((team) => team.slug === effectiveSlug)
  selectedTeamId.value = currentTeam?.id ?? availableTeams.value[0]?.id ?? null
}

const stopPolling = (): void => {
  if (pollTimer) {
    clearInterval(pollTimer)
    pollTimer = null
  }
}

const fetchStatus = async (): Promise<void> => {
  if (!pairingCode.value || status.value !== "idle") {
    stopPolling()
    return
  }

  try {
    const response = await api.get(`api/cli/pair/${pairingCode.value}/status`).json<{ status: PairingApiStatus }>()
    if (response.status === "pending") {
      return
    }

    status.value = response.status
    stopPolling()
  } catch (error: unknown) {
    if (error && typeof error === "object" && "response" in error) {
      const { response } = error as { response?: { status?: number } }
      if (response?.status === 404) {
        status.value = "invalid"
        errorMessage.value = null
        stopPolling()
        return
      }
      if (response?.status === 429) {
        status.value = "error"
        errorMessage.value = "Too many attempts. Please wait a moment and try again."
        stopPolling()
        return
      }
    }

    status.value = "error"
    errorMessage.value = error instanceof Error ? error.message : "Something went wrong. Please try again."
    stopPolling()
  }
}

const submitDecision = async (decision: "approve" | "deny"): Promise<void> => {
  if (!pairingCode.value || isSubmitting.value) {
    return
  }

  if (decision === "approve" && !selectedTeamId.value) {
    status.value = "error"
    errorMessage.value = "Please select a team before approving."
    return
  }

  isSubmitting.value = true
  pendingDecision.value = decision
  errorMessage.value = null

  try {
    const payload: {
      code: string
      decision: "approve" | "deny"
      team_id?: string
    } = {
      code: pairingCode.value,
      decision,
    }

    if (decision === "approve" && selectedTeamId.value) {
      payload.team_id = selectedTeamId.value
    }

    await api.post("api/cli/pair/decision", {
      json: payload,
    })

    status.value = decision === "approve" ? "approved" : "denied"
    stopPolling()

    setTimeout(() => {
      router.push("/")
    }, 6000)
  } catch (error: unknown) {
    status.value = "error"

    if (error && typeof error === "object" && "response" in error) {
      const { response } = error as { response?: { status?: number; json?: () => Promise<{ message?: string }> } }
      if (response?.status === 410) {
        status.value = "expired"
        errorMessage.value = null
        stopPolling()
      } else if (response?.status === 404) {
        errorMessage.value = "This pairing request is not valid. Please start a new pairing request from the CLI."
      } else if (response?.status === 403 && decision === "approve") {
        errorMessage.value = "You do not have access to this team."
      } else if (response?.status === 422 && decision === "approve") {
        errorMessage.value = "Please select a valid team before approving."
      } else {
        errorMessage.value = error instanceof Error ? error.message : "Something went wrong. Please try again."
      }
    } else {
      errorMessage.value = error instanceof Error ? error.message : "Something went wrong. Please try again."
    }
  } finally {
    isSubmitting.value = false
    pendingDecision.value = null
  }
}

watch(
  [availableTeams, () => teamsStore.effectiveTeamSlug],
  () => {
    if (!hasAvailableTeams.value) {
      selectedTeamId.value = null
      return
    }

    if (selectedTeamId.value && availableTeams.value.some((team) => team.id === selectedTeamId.value)) {
      if (availableTeams.value.length > 1) {
        return
      }
    }

    setDefaultTeamSelection()
  },
  { immediate: true },
)

onMounted(async () => {
  if (!pairingCode.value) {
    return
  }

  if (!teamsStore.hasTeams) {
    isLoadingTeams.value = true
    try {
      await teamsStore.fetchTeams()
    } finally {
      isLoadingTeams.value = false
    }
  }

  setDefaultTeamSelection()
  fetchStatus()
  pollTimer = setInterval(fetchStatus, pollIntervalMs)
})

onBeforeUnmount(() => {
  stopPolling()
})
</script>

<style scoped>
.cli-pair-page {
  display: flex;
  justify-content: center;
  align-items: flex-start;
  padding: 2.5rem 1.5rem;
}

.pairing-card {
  width: min(540px, 100%);
}

.title-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 1rem;
}

.title-user-wrap {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  max-width: 55%;
  min-width: 0;
}

.title-user {
  font-size: 0.9375rem;
  font-weight: 500;
  color: var(--p-text-muted-color);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.user-avatar {
  flex-shrink: 0;
}

.user-avatar-small {
  width: 1.5rem;
  height: 1.5rem;
  font-size: 0.8125rem;
}

.user-avatar-initials {
  background-color: var(--p-primary-color);
  color: var(--p-primary-contrast-color);
}

.subtitle {
  margin: 0 0 1.5rem;
  color: var(--p-text-muted-color);
}

.code-panel {
  margin-bottom: 1.5rem;
  padding: 1.25rem 1.5rem;
  border: 1px solid var(--p-surface-600);
  border-radius: var(--p-content-border-radius);
  background: var(--p-content-background);
}

.code-label {
  display: block;
  color: var(--p-text-muted-color);
}

.code-value {
  margin-top: 0.25rem;
  font-family: var(--font-mono);
  font-size: clamp(1.25rem, 6vw, 2rem);
  letter-spacing: 0.15em;
  overflow-wrap: anywhere;
  text-transform: uppercase;
}

.actions {
  display: flex;
  gap: 0.75rem;
  margin-top: 1.5rem;
}

.team-scope {
  margin-bottom: 1rem;
}

.team-label {
  display: block;
  font-size: 0.9375rem;
  font-weight: 600;
  margin-bottom: 0.5rem;
}

.team-helper {
  display: block;
  margin-top: 0.5rem;
  font-size: 0.875rem;
  color: var(--p-text-muted-color);
}

.team-error {
  display: block;
  margin-top: 0.5rem;
  font-size: 0.875rem;
  color: var(--danger);
}

.status-message,
.missing-code {
  margin-top: 1rem;
}

.w-full {
  width: 100%;
}

@media (max-width: 640px) {
  .title-row {
    align-items: flex-start;
    flex-direction: column;
    gap: 0.25rem;
  }

  .title-user-wrap {
    max-width: 100%;
  }
}
</style>
