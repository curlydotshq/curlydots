<template>
  <AuthSplitCard :waving="isWaving" :error-count="errorCount">
    <template #title>Sign in</template>
    <template #subtitle>{{ confirmsEmail ? "Sign in to confirm your email address." : "Enter your credentials to continue." }}</template>
    <Message v-if="inviteNotice" severity="info" :closable="false" class="error-message">
      {{ inviteNotice }}
    </Message>
    <Message v-if="socialError" severity="error" :closable="false" class="error-message">
      {{ socialError }}
    </Message>
    <!-- General error message -->
    <Message v-if="authStore.errors.message" severity="error" :closable="false" class="error-message">
      {{ authStore.errors.message[0] }}
    </Message>

    <form class="login-form" @submit.prevent="handleSubmit" @invalid.capture="errorCount++">
      <div class="field">
        <label for="email">Email</label>
        <InputText
          id="email"
          v-model="email"
          type="email"
          autocomplete="email"
          placeholder="you@example.com"
          :invalid="!!authStore.errors.email"
          @input="authStore.clearErrors()"
        />
        <small v-if="authStore.errors.email" class="error-text">
          {{ authStore.errors.email[0] }}
        </small>
      </div>

      <div class="field">
        <label for="password">Password</label>
        <Password
          inputId="password"
          v-model="password"
          :feedback="false"
          toggleMask
          placeholder="••••••••"
          autocomplete="current-password"
          :invalid="!!authStore.errors.password"
          @input="authStore.clearErrors()"
        />
        <small v-if="authStore.errors.password" class="error-text">
          {{ authStore.errors.password[0] }}
        </small>
      </div>

      <div class="options-row">
        <div class="remember-me">
          <Checkbox inputId="remember" v-model="remember" :binary="true" />
          <label for="remember">Remember me</label>
        </div>
        <router-link :to="{ name: 'forgot-password', query: redirectQuery(route.query.redirect) }" class="forgot-link"> Forgot password? </router-link>
      </div>

      <Button
        type="submit"
        :label="authStore.isLoading ? 'Signing in...' : 'Sign in'"
        :loading="authStore.isLoading"
        :disabled="authStore.isLoading"
        class="submit-button"
      />

      <SocialLoginButtons :remember="remember" />

      <div class="auth-link">
        Don't have an account?
        <router-link :to="{ name: 'signup', query: redirectQuery(route.query.redirect) }">Sign up</router-link>
      </div>
    </form>
  </AuthSplitCard>
</template>

<script setup lang="ts">
import { computed, ref } from "vue";
import { useRouter, useRoute } from "vue-router";
import AuthSplitCard from "./components/AuthSplitCard.vue";
import SocialLoginButtons from "./components/SocialLoginButtons.vue";
import InputText from "primevue/inputtext";
import Password from "primevue/password";
import Button from "primevue/button";
import Checkbox from "primevue/checkbox";
import Message from "primevue/message";
import useAuthStore from "./stores/auth";
import { localPath, postLoginPath, redirectQuery } from "./logic/postLogin";
import { socialErrorMessage } from "./logic/socialLogin";

const router = useRouter();
const route = useRoute();
const authStore = useAuthStore();

const email = ref("");
const errorCount = ref(0)
const isWaving = computed(() => email.value.trim().includes("@"))
const password = ref("");
const remember = ref(false);

const socialError = computed(() => socialErrorMessage(route.query.social_error));

const confirmsEmail = computed(() => localPath(route.query.redirect)?.startsWith("/email/verify/") === true);
const inviteNotice = computed(() =>
    route.query.invite === "1"
        ? "Please log in or sign up to accept your invitation."
        : null,
);

const handleSubmit = async (): Promise<void> => {
    try {
        const needsTwoFactorCode = await authStore.login({
            email: email.value,
            password: password.value,
            remember: remember.value,
        });
        if (needsTwoFactorCode) {
            await router.push({ name: "two-factor-challenge", query: redirectQuery(route.query.redirect) });
            return;
        }

        await router.push(await postLoginPath(route.query.redirect, authStore));
    } catch {
        errorCount.value++
    }
};
</script>

<style scoped>
.options-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 0.75rem;
  font-size: 0.875rem;
  color: var(--p-text-muted-color);
}

.remember-me {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
}

.forgot-link {
  color: inherit;
}

.forgot-link:hover {
  text-decoration: underline;
}
</style>
