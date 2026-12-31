<template>
  <main class="auth-split">
    <div class="auth-content">
      <AppLogo class="brand" />
      <div class="auth-form">
        <header>
          <h1><slot name="title" /></h1>
          <p v-if="$slots.subtitle"><slot name="subtitle" /></p>
        </header>
        <slot />
      </div>
      <nav v-if="PRIVACY_URL || TERMS_URL || IMPRINT_URL || contractLinks" class="legal-links" aria-label="Legal links">
        <a v-if="PRIVACY_URL" :href="PRIVACY_URL" target="_blank" rel="noopener noreferrer">Privacy</a>
        <a v-if="TERMS_URL" :href="TERMS_URL" target="_blank" rel="noopener noreferrer">Terms</a>
        <a v-if="IMPRINT_URL" :href="IMPRINT_URL" target="_blank" rel="noopener noreferrer">Imprint</a>
        <template v-if="contractLinks">
          <RouterLink to="/cancel-contracts">Cancel contracts here · Verträge hier kündigen</RouterLink>
          <RouterLink to="/withdraw">Withdraw from contract here · Vertrag hier widerrufen</RouterLink>
        </template>
      </nav>
    </div>
    <div class="auth-visual" v-view-transition-name="'auth-card-image'">
      <AuthDroid :waving="waving" :error-count="errorCount" />
    </div>
  </main>
</template>

<script setup lang="ts">
import AppLogo from '../../../components/AppLogo.vue'
import { IMPRINT_URL, PRIVACY_URL, TERMS_URL } from '../../../siteLinks'
import useContractLinksAvailable from '../../billing/logic/contractLinks'
import AuthDroid from './AuthDroid.vue'

defineProps<{ waving?: boolean; errorCount?: number }>()

const contractLinks = useContractLinksAvailable()
</script>

<style scoped>
.auth-split {
  display: grid;
  grid-template-columns: 1fr 1fr;
  min-height: 100dvh;
  background: var(--p-surface-950);
}

.auth-content {
  display: grid;
  grid-template-rows: 1fr auto 1fr;
  gap: 2rem;
  min-width: 0;
  padding: clamp(1.5rem, 5dvh, 2.5rem) 1.5rem;
}

.brand,
.legal-links {
  margin-left: clamp(0px, 6vw - 1.5rem, 4rem);
}

.brand {
  align-self: start;
  padding: 0;
}

.legal-links {
  align-self: end;
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem 1.25rem;
  font-size: 0.8125rem;
  color: var(--p-text-muted-color);
}

.legal-links a {
  color: inherit;
}

.auth-form {
  justify-self: center;
  width: 100%;
  max-width: 23rem;
  min-width: 0;
  overflow-wrap: anywhere;
}

header {
  margin-bottom: 1.25rem;
}

h1 {
  margin: 0;
  font-size: 1.5rem;
  font-weight: 500;
  letter-spacing: -0.02em;
}

header p {
  margin: 0.625rem 0 0;
  font-size: 0.9375rem;
  line-height: 1.5;
  color: var(--p-text-muted-color);
}

.auth-form :deep(form),
.auth-form :deep(.field) {
  display: flex;
  flex-direction: column;
  gap: 1.25rem;
}

.auth-form :deep(.field) {
  gap: 0.5rem;
  font-size: 0.875rem;
  color: var(--p-surface-200);
}

.auth-form :deep(.p-inputtext),
.auth-form :deep(.submit-button) {
  min-width: 0;
  width: 100%;
  min-height: 2.875rem;
  font-size: 0.9375rem;
  border-radius: var(--p-content-border-radius);
}

.auth-form :deep(.p-inputtext) {
  --p-inputtext-background: var(--p-surface-900);
}

.auth-form :deep(.error-message),
.auth-form :deep(.status-message) {
  margin-bottom: 1rem;
}

.auth-form :deep(.error-text) {
  color: var(--danger);
  font-size: 0.8125rem;
}

.auth-form :deep(.auth-link) {
  text-align: center;
  font-size: 0.875rem;
  color: var(--p-text-muted-color);
}

.auth-form :deep(.auth-link a) {
  color: var(--p-primary-color);
  font-weight: 500;
}

.legal-links a:hover,
.auth-form :deep(.auth-link a:hover) {
  text-decoration: underline;
}

.auth-visual {
  display: grid;
  place-items: center;
  min-width: 0;
  border-left: 1px solid var(--p-content-border-color);
  background: var(--p-surface-900);
}

@media (max-width: 768px) {
  .auth-split {
    grid-template-columns: 1fr;
  }

  .auth-visual {
    display: none;
  }
}
</style>
