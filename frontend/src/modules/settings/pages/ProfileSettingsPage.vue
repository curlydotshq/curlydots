<template>
  <AppPage title="Profile Settings">
    <div v-if="isLoading" class="page-state">
      <ProgressSpinner />
    </div>

    <section v-else class="page-section split" aria-labelledby="account-heading">
      <div>
        <h2 id="account-heading">Account</h2>
        <p>Update your username, email address, and password.</p>
      </div>
      <div>
        <PasswordSetupNotice v-if="!hasPassword" />
        <form class="settings-form" @submit.prevent="save">
          <div class="field">
            <label for="profile-name">Username</label>
            <InputText id="profile-name" v-model="name" :invalid="Boolean(errors.name)" />
            <small v-if="errors.name" class="error-text">{{ errors.name }}</small>
          </div>

          <div class="field">
            <label for="profile-email">Email Address</label>
            <InputText
              id="profile-email"
              v-model="email"
              type="email"
              :disabled="!hasPassword"
              :invalid="Boolean(errors.email)"
            />
            <small v-if="errors.email" class="error-text">{{ errors.email }}</small>
            <template v-if="isEmailUnconfirmed">
              <small class="hint-text">Not confirmed yet. Open the link we sent to {{ initialEmail }}.</small>
              <ResendVerificationButton />
            </template>
          </div>

          <template v-if="hasPassword">
            <div class="field">
              <label for="new-password">New Password</label>
              <Password
                id="new-password"
                v-model="newPassword"
                toggleMask
                :feedback="false"
                :invalid="Boolean(errors.password)"
              />
              <small v-if="errors.password" class="error-text">{{ errors.password }}</small>
            </div>

            <div class="field">
              <label for="new-password-confirmation">Confirm New Password</label>
              <Password
                id="new-password-confirmation"
                v-model="newPasswordConfirmation"
                :feedback="false"
                toggleMask
                :disabled="!isPasswordChangeRequested"
                :invalid="Boolean(errors.password_confirmation)"
              />
              <small v-if="errors.password_confirmation" class="error-text">{{ errors.password_confirmation }}</small>
            </div>

            <div class="confirm-password-section">
              <div class="field">
                <label for="confirm-password">Confirm Password</label>
                <Password
                  id="confirm-password"
                  v-model="currentPassword"
                  :feedback="false"
                  toggleMask
                  :disabled="!requiresCurrentPassword"
                  :invalid="Boolean(errors.current_password)"
                />
                <small v-if="!requiresCurrentPassword" class="hint-text">
                  Enabled automatically when you change email or request a password change.
                </small>
                <small v-if="errors.current_password" class="error-text">{{ errors.current_password }}</small>
              </div>
            </div>
          </template>

          <Message
            v-if="saveSuccess"
            severity="success"
            :closable="false"
            class="section-message"
            >{{ saveSuccess }}</Message
          >
          <Message v-if="saveError" severity="error" :closable="false" class="section-message">{{ saveError }}</Message>

          <div class="actions">
            <Button type="submit" label="Save Changes" :loading="isSaving" :disabled="isSaving || !hasChanges" />
          </div>
        </form>
      </div>
    </section>

    <template v-if="!isLoading">
      <NotificationsSection />
      <ConnectedAccountsSection />
      <TwoFactorSection />
      <DataAndPrivacySection />
    </template>
  </AppPage>
</template>

<script setup lang="ts">
import AppPage from "../../../components/AppPage.vue"
import type { ApiErrorBody } from "../../../api"
import { isApiError } from "../../../api"
import { useQueryClient } from "@tanstack/vue-query"
import { computed, onMounted, ref } from "vue"
import Button from "primevue/button"
import InputText from "primevue/inputtext"
import Message from "primevue/message"
import Password from "primevue/password"
import ProgressSpinner from "primevue/progressspinner"
import useAuthStore from "../../auth/stores/auth"
import ResendVerificationButton from "../../billing/components/ResendVerificationButton.vue"
import useStarterCredit from "../../billing/logic/useStarterCredit"
import ConnectedAccountsSection from "../components/ConnectedAccountsSection.vue"
import DataAndPrivacySection from "../components/DataAndPrivacySection.vue"
import NotificationsSection from "../components/NotificationsSection.vue"
import PasswordSetupNotice from "../components/PasswordSetupNotice.vue"
import TwoFactorSection from "../components/TwoFactorSection.vue"
import { updateUserEmail, updateUserName, updateUserPassword } from "../api/profileSettings"

interface FormErrors {
  name?: string
  email?: string
  password?: string
  password_confirmation?: string
  current_password?: string
}

const authStore = useAuthStore()
const queryClient = useQueryClient()
const { data: starterCredit } = useStarterCredit()
const isEmailUnconfirmed = computed(() => starterCredit.value?.email_verified === false)

const isLoading = ref(true)
const isSaving = ref(false)

const name = ref("")
const email = ref("")
const newPassword = ref("")
const newPasswordConfirmation = ref("")
const currentPassword = ref("")

const initialName = ref("")
const initialEmail = ref("")

const errors = ref<FormErrors>({})
const saveSuccess = ref("")
const saveError = ref("")

const hasErrors = (formErrors: FormErrors): boolean =>
  Object.values(formErrors).some((value) => typeof value === "string" && value.length > 0)

const hasPassword = computed(() => authStore.user?.has_password !== false)
const trimmedName = computed(() => name.value.trim())
const trimmedEmail = computed(() => email.value.trim())
const hasNameChanged = computed(() => trimmedName.value !== initialName.value)
const hasEmailChanged = computed(() => trimmedEmail.value !== initialEmail.value)
const isPasswordChangeRequested = computed(() => newPassword.value.length > 0 || newPasswordConfirmation.value.length > 0)
const requiresCurrentPassword = computed(() => hasEmailChanged.value || isPasswordChangeRequested.value)
const hasChanges = computed(() => hasNameChanged.value || hasEmailChanged.value || isPasswordChangeRequested.value)

const syncFromAuthenticatedUser = (resetPasswordFields: boolean): void => {
  const {user} = authStore
  if (!user) {
    return
  }

  name.value = user.name
  email.value = user.email
  initialName.value = user.name
  initialEmail.value = user.email

  if (resetPasswordFields) {
    currentPassword.value = ""
    newPassword.value = ""
    newPasswordConfirmation.value = ""
  }
}

const resetFeedback = (): void => {
  errors.value = {}
  saveSuccess.value = ""
  saveError.value = ""
}

const initialize = async (): Promise<void> => {
  isLoading.value = true

  if (!authStore.user) {
    await authStore.fetchUser()
  }

  syncFromAuthenticatedUser(true)
  isLoading.value = false
}

onMounted(async () => {
  await initialize()
})

const applyValidationErrors = (payload: ApiErrorBody): void => {

  const nextErrors: FormErrors = {
    name: payload.errors?.name?.[0],
    email: payload.errors?.email?.[0],
    password: payload.errors?.password?.[0],
    password_confirmation: payload.errors?.password_confirmation?.[0],
    current_password: payload.errors?.current_password?.[0],
  }

  errors.value = nextErrors

  if (!hasErrors(nextErrors) && payload.message) {
    saveError.value = payload.message
  }
}

const save = async (): Promise<void> => {
  resetFeedback()

  if (!trimmedName.value) {
    errors.value.name = "A username is required."
  }

  if (!trimmedEmail.value) {
    errors.value.email = "An email address is required."
  }

  if (isPasswordChangeRequested.value && !newPassword.value) {
    errors.value.password = "A new password is required."
  }

  if (isPasswordChangeRequested.value && newPassword.value !== newPasswordConfirmation.value) {
    errors.value.password_confirmation = "The new password confirmation does not match."
  }

  if (requiresCurrentPassword.value && !currentPassword.value.trim()) {
    errors.value.current_password = "Please confirm your current password to save these changes."
  }

  if (hasErrors(errors.value) || !hasChanges.value) {
    return
  }

  isSaving.value = true

  try {
    const successMessages: string[] = []

    if (hasNameChanged.value) {
      const nameResponse = await updateUserName(trimmedName.value)
      authStore.user = nameResponse.data
      syncFromAuthenticatedUser(false)
      successMessages.push(nameResponse.message)
    }

    if (hasEmailChanged.value) {
      const emailResponse = await updateUserEmail(trimmedEmail.value, currentPassword.value.trim())
      authStore.user = emailResponse.data
      void queryClient.invalidateQueries({ queryKey: ["starter-credit"] })
      syncFromAuthenticatedUser(false)
      successMessages.push(emailResponse.message)
    }

    if (isPasswordChangeRequested.value) {
      const passwordResponse = await updateUserPassword(
        currentPassword.value.trim(),
        newPassword.value,
        newPasswordConfirmation.value,
      )
      successMessages.push(passwordResponse.message)
    }

    currentPassword.value = ""
    newPassword.value = ""
    newPasswordConfirmation.value = ""
    saveSuccess.value = successMessages.join(" ")
  } catch (error) {
    if (isApiError(error)) {
      const { response } = error

      if (response.status === 422) {
        applyValidationErrors(error.data ?? {})
      } else {
        saveError.value = "Unable to save profile settings right now."
      }
    } else {
      saveError.value = "Unable to save profile settings right now."
    }
  } finally {
    isSaving.value = false
  }
}
</script>

<style scoped>
.settings-form {
  display: flex;
  flex-direction: column;
  gap: 1.5rem;
}

.field :deep(.p-password) {
  display: flex;
}

.field :deep(.p-password-input) {
  width: 100%;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.field label {
  font-weight: 500;
}

.error-text {
  color: var(--danger);
  font-size: 0.8125rem;
}

.hint-text {
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
}

.section-message {
  margin: 0;
}

.confirm-password-section {
  margin-top: 0.5rem;
  padding-top: 1rem;
  border-top: 1px solid var(--p-content-border-color);
}

.actions {
  display: flex;
  justify-content: flex-end;
}
</style>
