<template>
  <div v-if="providers.length > 0" class="social-login">
    <div class="divider"><span>or</span></div>
    <Button
      v-for="provider in providers"
      :key="provider"
      as="a"
      :href="hrefFor(provider)"
      :icon="`pi pi-${provider}`"
      :label="`Continue with ${providerLabels[provider]}`"
      severity="secondary"
      outlined
      class="submit-button"
    />
  </div>
</template>

<script setup lang="ts">
import { onMounted, ref } from "vue"
import { useRoute } from "vue-router"
import Button from "primevue/button"
import { backendUrl } from "../../../api"
import { fetchSocialLoginState } from "../api/socialLogin"
import { providerLabels } from "../logic/socialLogin"
import type { SocialProvider } from "../logic/socialLogin"

const props = defineProps<{ remember?: boolean }>()

const route = useRoute()
const providers = ref<SocialProvider[]>([])

const hrefFor = (provider: SocialProvider): string => {
  const query = new URLSearchParams()
  if (typeof route.query.redirect === "string") {
    query.set("redirect", route.query.redirect)
  }
  if (props.remember) {
    query.set("remember", "1")
  }
  return backendUrl(`auth/${provider}/redirect?${query.toString()}`)
}

onMounted(async () => {
  try {
    const state = await fetchSocialLoginState()
    providers.value = state.providers
  } catch {
    // Password sign-in still works without the provider list
  }
})
</script>

<style scoped>
.social-login {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.divider {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
}

.divider::before,
.divider::after {
  flex: 1;
  height: 1px;
  background: var(--p-content-border-color);
  content: "";
}

.social-login a {
  text-decoration: none;
}
</style>
