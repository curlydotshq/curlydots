<template>
  <RouterView v-if="$route.meta.guest" />
  <div v-else class="invitation-layout">
    <AppLogo />
    <slot><RouterView /></slot>
    <nav v-if="contractLinks" class="contract-links" aria-label="Contracts">
      <RouterLink to="/cancel-contracts">Cancel contracts here · Verträge hier kündigen</RouterLink>
      <RouterLink to="/withdraw">Withdraw from contract here · Vertrag hier widerrufen</RouterLink>
    </nav>
  </div>
</template>

<script setup lang="ts">
import AppLogo from '../components/AppLogo.vue'
import useContractLinksAvailable from '../modules/billing/logic/contractLinks'

const contractLinks = useContractLinksAvailable()
</script>

<style scoped>
.invitation-layout {
  min-height: 100dvh;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 1.5rem;
  padding: clamp(1rem, 3vw, 1.5rem);

  background-color: var(--p-surface-950);
}
.contract-links {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 0.5rem 1.5rem;
  font-size: 0.8125rem;
}
.contract-links a {
  color: var(--p-text-muted-color);
}
</style>
