<template>
  <section v-if="isShown && starterCredit" class="starter-credit" aria-labelledby="starter-credit-title">
    <h4 id="starter-credit-title">Get {{ amount }} of free AI credit</h4>
    <p>AI credit pays for your AI translations. It is valid for {{ starterCredit.valid_days }} days.</p>
    <ol :class="{ single: starterCredit.email_verified || starterCredit.team_slug }">
      <li v-if="!starterCredit.email_verified">
        <div>
          <strong>Confirm your email address</strong>
          <span>
            Open the link we sent to <b>{{ authStore.user?.email }}</b>.
            <RouterLink :to="{ name: 'settings-profile' }">Change address</RouterLink>
          </span>
          <ResendVerificationButton />
        </div>
      </li>
      <li v-if="!starterCredit.team_slug">
        <div>
          <strong>Create a team</strong>
          <span>Your projects live in a team, and the {{ amount }} is added to it.</span>
        </div>
      </li>
    </ol>
  </section>
</template>

<script setup lang="ts">
import { computed } from "vue"
import useAuthStore from "../../auth/stores/auth"
import { formatUsdMicros } from "../logic/money"
import useStarterCredit from "../logic/useStarterCredit"
import ResendVerificationButton from "./ResendVerificationButton.vue"

const props = defineProps<{
  /** The team whose empty state shows the steps. Only the user's first team gets the credit. */
  teamSlug?: string | null
}>()

const authStore = useAuthStore()
const { data: starterCredit } = useStarterCredit()
const amount = computed(() => formatUsdMicros(starterCredit.value?.amount_usd_micros ?? 0))
const isShown = computed(
  () => starterCredit.value?.available === true && (!starterCredit.value.team_slug || starterCredit.value.team_slug === props.teamSlug),
)
</script>

<style scoped>
.starter-credit {
  padding: 1.25rem 1.5rem 1.5rem;
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
}
h4 {
  margin: 0;
  font-size: 1rem;
  font-weight: 500;
}
p {
  margin: 0.25rem 0 0;
  color: var(--p-text-muted-color);
}
ol {
  display: grid;
  gap: 1.25rem;
  margin: 1.25rem 0 0;
  padding: 0;
  list-style: none;
  counter-reset: step;
}
li {
  display: flex;
  gap: 1rem;
  counter-increment: step;
}
ol:not(.single) li::before {
  content: counter(step);
  display: grid;
  flex: none;
  place-items: center;
  width: 1.75rem;
  height: 1.75rem;
  border: 1px solid var(--p-surface-500);
  border-radius: 50%;
  font-family: var(--font-mono);
  font-size: 0.875rem;
}
li > div {
  display: grid;
  min-width: 0;
}
.resend {
  margin-top: 0.75rem;
}
strong,
b {
  font-weight: 500;
}
li span {
  color: var(--p-text-muted-color);
}
b,
a {
  color: var(--p-text-color);
}
a {
  white-space: nowrap;
  text-decoration: underline;
  text-underline-offset: 0.25em;
}
</style>
