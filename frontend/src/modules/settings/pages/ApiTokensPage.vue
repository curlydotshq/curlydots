<template>
  <AppPage title="API Tokens" description="Manage team-scoped API tokens for the CLI.">
    <template #actions>
      <Button label="Create Token" icon="pi pi-plus" @click="showModal = true" />
    </template>

    <Message v-if="pageError" severity="error" :closable="false" class="page-message">{{ pageError }}</Message>
    <Message v-if="success" severity="success" :closable="false" class="page-message">{{ success }}</Message>

    <div v-if="existingTokens.length > 0">
      <DataTable
        :value="existingTokens"
                paginator
        :rows="pagination.per_page"
        :totalRecords="pagination.total"
        :first="(pagination.current_page - 1) * pagination.per_page"
        :rowsPerPageOptions="[10, 15, 25, 50]"
        lazy
        @page="handlePage"
      >
        <Column field="name" header="Name" />
        <Column field="last_used_at" header="Last Used" body-class="meta">
          <template #body="{ data }">
            {{ data.last_used_at ? formatDate(data.last_used_at) : 'Never' }}
          </template>
        </Column>
        <Column header="Status">
          <template #body="{ data }">
            <span :class="{ 'status-deactivated': data.is_deactivated }">
              {{ data.is_deactivated ? 'Deactivated' : 'Active' }}
            </span>
          </template>
        </Column>
        <Column header="Actions" :style="{ width: '80px' }">
          <template #body="{ data }">
            <Button icon="pi pi-ellipsis-v" text rounded size="small" @click="showTokenDetails(data)" />
          </template>
        </Column>
      </DataTable>
    </div>

    <EmptyState
      v-else-if="hasLoadedTokens"
      illustration="keys"
      as="h2"
      title="No API tokens yet"
      description="Create a token to push and pull translations from CI or a script."
    >
      <Button label="Create token" icon="pi pi-plus" @click="showModal = true" />
    </EmptyState>

    <Dialog
      :visible="showModal"
      modal
      header="Create API Token"
      :style="{ width: '32rem' }"
      :dismissable-mask="true"
      @update:visible="(value) => (value ? (showModal = true) : handleModalClose())"
    >
      <div v-if="!token" class="token-form">
        <div class="field">
          <label for="token-name">Token name</label>
          <InputText
            id="token-name"
            v-model="tokenName"
            placeholder="e.g. GitHub Actions"
            class="w-full"
            :invalid="!!fieldErrors.name"
          />
          <small v-if="fieldErrors.name" class="error-text">{{ fieldErrors.name }}</small>
        </div>

        <div class="field">
          <label for="token-team">Team</label>
          <Select
            id="token-team"
            v-model="selectedTeamId"
            :options="teams"
            option-label="name"
            option-value="id"
            placeholder="Choose a team"
            class="w-full"
            :loading="isLoadingTeams"
            :disabled="isSubmitting"
            :invalid="!!fieldErrors.team_id"
          />
          <small v-if="fieldErrors.team_id" class="error-text">{{ fieldErrors.team_id }}</small>
        </div>
      </div>

      <div v-if="token" class="token-result-modal">
        <Message severity="warn" :closable="false" class="message">
          Copy this token now. You won't be able to see it again.
        </Message>
        <div class="token-display">
          <InputText
            :modelValue="token"
            :type="isTokenVisible ? 'text' : 'password'"
            readonly
            class="w-full"
            @focus="isTokenVisible = true"
            @blur="isTokenVisible = false"
          />
          <Button label="Copy" icon="pi pi-copy" severity="secondary" @click="copyToken" />
        </div>
      </div>

      <template #footer>
        <Button v-if="!token" label="Cancel" severity="secondary" @click="handleModalClose" :disabled="isSubmitting" />
        <Button
          v-if="!token"
          label="Generate Token"
          icon="pi pi-key"
          :loading="isSubmitting"
          :disabled="isSubmitting || !selectedTeamId || !tokenName"
          @click="generateToken"
        />
        <Button v-if="token" label="Done" @click="handleModalClose" />
      </template>
    </Dialog>

    <Dialog
      :visible="showDetailsModal"
      modal
      header="Token Details"
      :style="{ width: '32rem' }"
      :dismissable-mask="true"
      @update:visible="(value) => (value ? (showDetailsModal = true) : handleDetailsModalClose())"
    >
      <Message v-if="modalError" severity="error" :closable="false" class="message">{{ modalError }}</Message>
      <Message v-if="modalSuccess" severity="success" :closable="false" class="message">{{ modalSuccess }}</Message>

      <div v-if="selectedToken" class="token-details">
        <div class="detail-row">
          <strong>Name:</strong>
          <span>{{ selectedToken.name }}</span>
        </div>
        <div class="detail-row">
          <strong>{{ scopeLabel }}</strong>
          <span>{{ scopeValue }}</span>
        </div>
        <div class="detail-row">
          <strong>Created By:</strong>
          <span>{{ selectedToken.created_by }}</span>
        </div>
        <div class="detail-row">
          <strong>Token Suffix:</strong>
          <div class="suffix-display">
            <span class="token-suffix">
              <span v-if="detailsSuffixVisible">...{{ selectedToken.secret_suffix }}</span>
              <span v-else>••••••</span>
            </span>
            <Button
              :icon="detailsSuffixVisible ? 'pi pi-eye-slash' : 'pi pi-eye'"
              text
              rounded
              size="small"
              @click="detailsSuffixVisible = !detailsSuffixVisible"
            />
          </div>
        </div>
        <div class="detail-row">
          <strong>Status:</strong>
          <span :class="{ 'status-deactivated': selectedToken.is_deactivated }">
            {{ selectedToken.is_deactivated ? 'Deactivated' : 'Active' }}
          </span>
        </div>
        <div class="detail-row">
          <strong>Last Used:</strong>
          <span>{{ selectedToken.last_used_at ? formatDate(selectedToken.last_used_at) : 'Never' }}</span>
        </div>
        <div class="detail-row">
          <strong>Created:</strong>
          <span>{{ formatDate(selectedToken.created_at) }}</span>
        </div>
      </div>
      <template #footer>
        <div class="modal-actions">
          <Button
            v-if="selectedToken && !selectedToken.is_deactivated"
            label="Deactivate"
            icon="pi pi-ban"
            severity="secondary"
            type="button"
            @click="requestDeactivate(selectedToken.id)"
          />
          <Button
            v-if="selectedToken && selectedToken.is_deactivated"
            label="Activate"
            icon="pi pi-check"
            type="button"
            @click="reactivateToken(selectedToken.id)"
          />
          <Button
            v-if="selectedToken"
            label="Delete"
            icon="pi pi-trash"
            severity="danger"
            type="button"
            @click="requestDelete(selectedToken.id)"
          />
        </div>
      </template>
    </Dialog>

    <Dialog
      :visible="showConfirmModal"
      modal
      header="Confirm Action"
      :style="{ width: '28rem' }"
      :dismissable-mask="true"
      @update:visible="(value) => (value ? (showConfirmModal = true) : closeConfirmModal())"
    >
      <p class="confirm-message">{{ confirmMessage }}</p>
      <div v-if="confirmRequiresName" class="confirm-input">
        <label for="confirm-token-name">
          Type the token name: <span class="confirm-chip">"{{ confirmExpectedName }}"</span> to confirm.
        </label>
        <InputText
          id="confirm-token-name"
          v-model="confirmNameInput"
          :invalid="!!confirmNameError"
          placeholder="Enter token name"
          class="w-full"
        />
        <small v-if="confirmNameError" class="error-text">{{ confirmNameError }}</small>
      </div>
      <template #footer>
        <div class="modal-actions">
          <Button type="button" label="Cancel" severity="secondary" text @click="closeConfirmModal" />
          <Button type="button" :label="confirmActionLabel" :severity="confirmSeverity" @click="confirmAction" />
        </div>
      </template>
    </Dialog>
  </AppPage>
</template>

<script setup lang="ts">
import AppPage from '../../../components/AppPage.vue'
import EmptyState from '../../../components/EmptyState.vue'
import { computed, onMounted, ref } from 'vue'
import Message from 'primevue/message'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import Select from 'primevue/select'
import DataTable from 'primevue/datatable'
import Column from 'primevue/column'
import Dialog from 'primevue/dialog'
import api, { isApiError } from '../../../api'
import useTeamsStore from '../../teams/stores/teams'

interface TokenResponse {
  token: string
}

interface ApiToken {
  id: string
  name: string
  type?: 'api_token' | 'cli_session'
  secret_suffix: string
  created_by: string
  team?: {
    id: string
    name: string
  } | null
  project: {
    id: string
    name: string
  } | null
  is_deactivated: boolean
  last_used_at: string | null
  created_at: string
}

interface PaginationMeta {
  current_page: number
  last_page: number
  per_page: number
  total: number
}

type TokenErrors = Partial<Record<'name' | 'team_id', string>>

const teamsStore = useTeamsStore()

const tokenName = ref('')
const selectedTeamId = ref<string | null>(null)
const token = ref<string | null>(null)
const pageError = ref<string | undefined>(undefined)
const success = ref<string | undefined>(undefined)
const fieldErrors = ref<TokenErrors>({})
const isSubmitting = ref(false)
const isLoadingTeams = ref(false)
const existingTokens = ref<ApiToken[]>([])
const hasLoadedTokens = ref(false)
const pagination = ref<PaginationMeta>({
  current_page: 1,
  last_page: 1,
  per_page: 15,
  total: 0,
})
const showModal = ref(false)
const isTokenVisible = ref(false)
const showDetailsModal = ref(false)
const selectedToken = ref<ApiToken | null>(null)
const detailsSuffixVisible = ref(false)
const modalError = ref<string | undefined>(undefined)
const modalSuccess = ref<string | undefined>(undefined)
const showConfirmModal = ref(false)
const confirmMessage = ref('')
const confirmActionLabel = ref('Confirm')
const confirmSeverity = ref<'danger' | undefined>()
const confirmActionHandler = ref<(() => Promise<void>) | null>(null)
const confirmRequiresName = ref(false)
const confirmExpectedName = ref('')
const confirmNameInput = ref('')
const confirmNameError = ref('')

const teams = computed(() => teamsStore.teams)
const scopeLabel = computed(() => selectedToken.value?.type === 'cli_session' ? 'Project:' : 'Team:')
const scopeValue = computed(() => {
  const token = selectedToken.value
  if (!token) {return 'N/A'}

  if (token.type === 'cli_session') {
    return token.project?.name || 'N/A'
  }

  return token.team?.name || token.project?.name || 'N/A'
})

const formatDate = (isoString: string): string => {
  const date = new Date(isoString)
  return new Intl.DateTimeFormat('en-US', {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(date)
}

const getApiErrorMessage = (error: unknown, fallback: string): string => {
  if (error && typeof error === 'object' && 'response' in error) {
    const { response } = error as { response?: Response }
    if (response) {
      return `${fallback} (HTTP ${response.status})`
    }
  }

  if (error instanceof Error && error.message) {
    return `${fallback} (${error.name}: ${error.message})`
  }

  return fallback
}

const showTokenDetails = (token: ApiToken): void => {
  selectedToken.value = token
  detailsSuffixVisible.value = false
  showDetailsModal.value = true
}

const handleDetailsModalClose = (): void => {
  showDetailsModal.value = false
  selectedToken.value = null
  detailsSuffixVisible.value = false
  modalError.value = undefined
  modalSuccess.value = undefined
}

const syncSelectedToken = (tokenId: string): void => {
  const nextToken = existingTokens.value.find((token) => token.id === tokenId) ?? null
  if (!nextToken) {
    handleDetailsModalClose()
    return
  }

  selectedToken.value = nextToken
}

interface ConfirmModalOptions {
  message: string
  label: string
  severity: 'danger' | undefined
  action: () => Promise<void>
}

const openConfirmModal = (options: ConfirmModalOptions): void => {
  const { message, label, severity, action } = options
  confirmMessage.value = message
  confirmActionLabel.value = label
  confirmSeverity.value = severity
  confirmActionHandler.value = action
  showConfirmModal.value = true
}

const openDeleteConfirmModal = (tokenName: string, action: () => Promise<void>): void => {
  openConfirmModal({
    message: 'Are you sure you want to delete this token? This permanently removes it and cannot be undone.',
    label: 'Delete',
    severity: 'danger',
    action,
  })
  confirmRequiresName.value = true
  confirmExpectedName.value = tokenName
  confirmNameInput.value = ''
  confirmNameError.value = ''
}

const closeConfirmModal = (): void => {
  showConfirmModal.value = false
  confirmMessage.value = ''
  confirmActionLabel.value = 'Confirm'
  confirmSeverity.value = undefined
  confirmActionHandler.value = null
  confirmRequiresName.value = false
  confirmExpectedName.value = ''
  confirmNameInput.value = ''
  confirmNameError.value = ''
}

const confirmAction = async (): Promise<void> => {
  if (!confirmActionHandler.value) {return}
  if (confirmRequiresName.value) {
    if (!confirmNameInput.value.trim()) {
      confirmNameError.value = 'Token name is required.'
      return
    }
    if (confirmNameInput.value.trim() !== confirmExpectedName.value) {
      confirmNameError.value = 'Token name does not match.'
      return
    }
  }
  const action = confirmActionHandler.value
  closeConfirmModal()
  await action()
}

const handleModalClose = (): void => {
  showModal.value = false
  token.value = null
  tokenName.value = ''
  selectedTeamId.value = null
  fieldErrors.value = {}
  pageError.value = undefined
  success.value = undefined
  isTokenVisible.value = false
}

const copyToken = async (): Promise<void> => {
  if (!token.value) {return}
  try {
    await navigator.clipboard.writeText(token.value)
    success.value = 'Token copied to clipboard.'
  } catch {
    success.value = undefined
    pageError.value = 'Unable to copy token. Please copy it manually.'
  }
}

const requestDeactivate = (tokenId: string): void => {
  openConfirmModal({
    message: 'Are you sure you want to deactivate this token? This immediately results in any requests using this token being rejected. You can activate it again later.',
    label: 'Deactivate',
    severity: undefined,
    action: () => deactivateToken(tokenId),
  })
}

const deactivateToken = async (tokenId: string): Promise<void> => {
  modalError.value = undefined
  modalSuccess.value = undefined
  try {
    await api.patch(`api/cli/api-tokens/${tokenId}/revoke`).json()
    modalSuccess.value = 'Token deactivated successfully.'
    await fetchTokens()
    syncSelectedToken(tokenId)
  } catch (error) {
    modalError.value = getApiErrorMessage(error, 'Failed to deactivate token.')
  }
}

const reactivateToken = async (tokenId: string): Promise<void> => {
  modalError.value = undefined
  modalSuccess.value = undefined
  try {
    await api.patch(`api/cli/api-tokens/${tokenId}/reactivate`).json()
    modalSuccess.value = 'Token activated successfully.'
    await fetchTokens()
    syncSelectedToken(tokenId)
  } catch (error) {
    modalError.value = getApiErrorMessage(error, 'Failed to activate token.')
  }
}

const requestDelete = (tokenId: string): void => {
  const tokenName = selectedToken.value?.name ?? ''
  openDeleteConfirmModal(tokenName, () => deleteToken(tokenId))
}

const deleteToken = async (tokenId: string): Promise<void> => {
  modalError.value = undefined
  modalSuccess.value = undefined
  try {
    await api.delete(`api/cli/api-tokens/${tokenId}`).json()
    modalSuccess.value = 'Token deleted successfully.'
    await fetchTokens()
    handleDetailsModalClose()
  } catch (error) {
    modalError.value = getApiErrorMessage(error, 'Failed to delete token.')
  }
}

const generateToken = async (): Promise<void> => {
  if (!selectedTeamId.value) {return}

  if (!tokenName.value.trim()) {
    fieldErrors.value = { ...fieldErrors.value, name: 'Token name is required.' }
    pageError.value = undefined
    return
  }

  pageError.value = undefined
  success.value = undefined
  fieldErrors.value = {}
  token.value = null
  isSubmitting.value = true

  try {
    const response = await api
      .post('api/cli/api-tokens', {
        json: {
          name: tokenName.value,
          team_id: selectedTeamId.value,
        },
      })
      .json<TokenResponse>()

    token.value = response.token
    await fetchTokens()
  } catch (error) {
    const apiError = isApiError(error) ? error : undefined
    const data = apiError?.data
    if (apiError?.response.status === 422 && data?.errors) {
      fieldErrors.value = {
        name: data.errors.name?.[0],
        team_id: data.errors.team_id?.[0],
      }
    }
    if (!fieldErrors.value.name && !fieldErrors.value.team_id) {
      pageError.value = data?.message || 'Failed to create token.'
    }
  } finally {
    isSubmitting.value = false
  }
}

const fetchTokens = async (page = 1, perPage = pagination.value.per_page): Promise<void> => {
  try {
    const response = await api
      .get('api/cli/api-tokens', {
        searchParams: {
          page: String(page),
          per_page: String(perPage),
        },
      })
      .json<{ data: ApiToken[]; meta: PaginationMeta }>()
    existingTokens.value = response.data
    hasLoadedTokens.value = true
    pagination.value = response.meta
  } catch (error) {
    console.error('Failed to fetch tokens:', error)
  }
}

const handlePage = (event: { page: number; rows: number }): void => {
  const nextPage = event.page + 1
  fetchTokens(nextPage, event.rows)
}

onMounted(async () => {
  isLoadingTeams.value = true
  try {
    await teamsStore.fetchTeams()
    const initialTeam = teamsStore.currentTeam ?? teams.value[0]
    if (initialTeam) {
      selectedTeamId.value = initialTeam.id
    }
  } catch (error) {
    pageError.value = 'Failed to load teams.'
    console.error('Failed to load teams:', error)
  } finally {
    isLoadingTeams.value = false
  }
  await fetchTokens()
})
</script>

<style scoped>
.token-form {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.field label {
  font-weight: 500;
  font-size: 0.9375rem;
}

.token-result-modal {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.token-display {
  display: flex;
  gap: 0.75rem;
  align-items: center;
}

.error-text {
  color: var(--danger);
  font-size: 0.8125rem;
}

.message {
  margin-bottom: 1rem;
}

.w-full {
  width: 100%;
}

.modal-actions {
  display: flex;
  gap: 0.5rem;
  justify-content: flex-end;
}

.confirm-message {
  margin: 0;
  color: var(--p-text-color);
  font-size: 0.9375rem;
  line-height: 1.4;
}

.confirm-input {
  margin-top: 1rem;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.confirm-input label {
  font-size: 0.9375rem;
  color: var(--p-text-muted-color);
}

.token-details {
  display: flex;
  flex-direction: column;
}

.detail-row:last-child {
  border-bottom: none;
}

.suffix-display {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.token-suffix {
  min-width: 5rem;
  font-family: var(--font-mono);
}

.confirm-chip {
  color: var(--p-text-color);
  font-family: var(--font-mono);
  user-select: none;
}

.detail-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 1rem;
  min-height: 2rem;
  padding: 0.625rem 0;
  border-bottom: 1px solid var(--p-content-border-color);
}

.detail-row strong {
  color: var(--p-text-muted-color);
  font-weight: 400;
}

.status-deactivated {
  color: var(--p-text-muted-color);
}
</style>
