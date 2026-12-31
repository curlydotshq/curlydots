<template>
  <section v-if="isHosted" class="page-section split" aria-labelledby="data-and-account">
    <div>
      <h2 id="data-and-account">Data and account</h2>
      <p>GDPR data exports and account deletion are handled by our support team.</p>
    </div>
    <div class="blocks">
      <div class="block">
        <h3>GDPR data export</h3>
        <p class="description">
          Request a copy of the personal data we store for your account.
          <template v-if="accountEmail">
            Write from <strong class="account-email">{{ accountEmail }}</strong> so we can verify your request, and
            mention if you also need a full export for a team you own.
          </template>
          <template v-else>
            Write from your account email address so we can verify your request, and mention if you also need a full
            export for a team you own.
          </template>
        </p>
        <div class="actions">
          <Button
            as="a"
            :href="exportMailto"
            label="Request data export"
            icon="pi pi-envelope"
            severity="secondary"
            size="small"
            outlined
          />
          <span class="email-hint">or email {{ SUPPORT_EMAIL }}</span>
        </div>
      </div>

      <div class="block">
        <h3>Account deletion</h3>
        <p class="description">
          Ask our support team to permanently delete your account.
          <template v-if="accountEmail">
            Please write from <strong class="account-email">{{ accountEmail }}</strong> so we can confirm ownership.
          </template>
          <template v-else> Please write from your account email address so we can confirm ownership. </template>
          If you own a team with other members or an active paid plan, cancel any subscription in Billing settings first
          or let us know whether to transfer ownership or remove the team as well. Statutory retention periods still
          apply to billing records.
        </p>
        <div class="actions">
          <Button
            as="a"
            :href="deletionMailto"
            label="Request account deletion"
            icon="pi pi-envelope"
            severity="secondary"
            size="small"
            outlined
          />
          <span class="email-hint">or email {{ SUPPORT_EMAIL }}</span>
        </div>
      </div>

      <p v-if="CONTACT_URL && PRIVACY_URL" class="footer-note">
        You can also reach us via the
        <a :href="CONTACT_URL" class="inline-link" target="_blank" rel="noopener noreferrer">contact form</a>, or read
        how we process your data in our
        <a :href="PRIVACY_URL" class="inline-link" target="_blank" rel="noopener noreferrer">Privacy Notice</a>.
      </p>
    </div>
  </section>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import { computed } from "vue"

import useAuthStore from "../../auth/stores/auth"
import { CONTACT_URL, PRIVACY_URL, SUPPORT_EMAIL } from "../../../siteLinks"
import { buildSupportMailto, canRequestAccountSupport } from "../logic/supportRequests"

const authStore = useAuthStore()

const isHosted = computed(() => canRequestAccountSupport(authStore.user))
const accountEmail = computed(() => authStore.user?.email ?? "")
const accountDetails = computed(() => ({
  email: authStore.user?.email,
  publicId: authStore.user?.public_id,
}))

const exportMailto = computed(() => buildSupportMailto("gdpr-export", accountDetails.value))
const deletionMailto = computed(() => buildSupportMailto("account-deletion", accountDetails.value))
</script>

<style scoped>
.blocks {
  display: flex;
  flex-direction: column;
  gap: 1.5rem;
}

.block {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.75rem;
}

.block + .block {
  padding-top: 1.5rem;
  border-top: 1px solid var(--p-content-border-color);
}

h3 {
  margin: 0;
  font-size: 0.9375rem;
  font-weight: 500;
}

.description,
.footer-note {
  margin: 0;
  color: var(--p-text-muted-color);
}

.account-email {
  color: var(--p-text-color);
  font-weight: 500;
  overflow-wrap: anywhere;
}

.actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.75rem;
  margin-top: 0.25rem;
}

.email-hint {
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}

.footer-note {
  padding-top: 1.25rem;
  border-top: 1px solid var(--p-content-border-color);
  font-size: 0.875rem;
}

.inline-link {
  color: var(--p-text-color);
  text-decoration: underline;
  text-underline-offset: 2px;
}

.inline-link:hover {
  color: var(--p-primary-color);
}
</style>
