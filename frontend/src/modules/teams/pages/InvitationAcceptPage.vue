<template>
  <div class="invitation-page">
    <Card class="invitation-card">
      <template #title>Team invitation</template>

      <template #content>
        <div v-if="isLoading" class="loading-state">
          <ProgressSpinner />
        </div>

        <Message v-else-if="error" severity="error" :closable="false" class="error-message">
          {{ error }}
        </Message>

        <div v-else-if="invitation" class="invitation-details">
          <p class="summary">
            <strong>{{ invitation.inviter.name }}</strong> invited you to join
            <strong>{{ invitation.team.name }}</strong> as {{ formatRoleWithArticle(invitation.role) }}.
          </p>
          <p class="role-summary">{{ getInvitationRoleDescription(invitation.role) }}</p>

          <Message v-if="emailMismatch" severity="warn" :closable="false" class="error-message">
            This invitation was sent to {{ invitation.email }}. Please log in with that email.
          </Message>

          <div class="actions">
            <Button
              v-if="emailMismatch"
              label="Log out and switch account"
              severity="secondary"
              @click="handleLogout"
            />
            <template v-else>
              <Button
                label="Decline"
                severity="secondary"
                text
                :loading="isSubmitting"
                :disabled="isSubmitting"
                @click="handleDecision('deny')"
              />
              <Button
                label="Accept invitation"
                :loading="isSubmitting"
                :disabled="isSubmitting"
                @click="handleDecision('accept')"
              />
            </template>
          </div>
        </div>
      </template>
    </Card>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from "vue";
import { useRoute, useRouter } from "vue-router";
import Card from "primevue/card";
import Button from "primevue/button";
import Message from "primevue/message";
import ProgressSpinner from "primevue/progressspinner";
import useAuthStore from "../../auth/stores/auth";
import {
    acceptInvitation,
    denyInvitation,
    fetchInvitation,
} from "../api/invitations";
import {
    formatRoleWithArticle,
    getInvitationRoleDescription,
} from "../logic/roles";
import type { TeamInvitationDetail } from "../types";

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();

const invitation = ref<TeamInvitationDetail | null>(null);
const error = ref<string | null>(null);
const isLoading = ref(true);
const isSubmitting = ref(false);

const uuid = computed(() =>
    typeof route.params.uuid === "string" ? route.params.uuid : "",
);
const token = computed(() =>
    typeof route.query.token === "string" ? route.query.token : "",
);

const emailMismatch = computed(() => {
    if (!invitation.value || !authStore.user) {
        return false;
    }

    return (
        invitation.value.email.toLowerCase() !==
        authStore.user.email.toLowerCase()
    );
});

const loadInvitation = async (): Promise<void> => {
    if (!uuid.value || !token.value) {
        error.value = "Invitation link is invalid.";
        isLoading.value = false;
        return;
    }

    try {
        // Also for guests: the server then lets this session sign up as an invited person
        const response = await fetchInvitation(uuid.value, token.value);
        if (!authStore.isAuthenticated) {
            await router.replace(
                `/login?invite=1&redirect=${encodeURIComponent(route.fullPath)}`,
            );
            return;
        }
        invitation.value = response.data;
    } catch {
        error.value = "Invitation link is invalid or has expired.";
    } finally {
        isLoading.value = false;
    }
};

const handleDecision = async (decision: "accept" | "deny"): Promise<void> => {
    if (!invitation.value) {
        return;
    }

    isSubmitting.value = true;
    error.value = null;

    try {
        const handler =
            decision === "accept" ? acceptInvitation : denyInvitation;
        const response = await handler(
            invitation.value.uuid,
            invitation.value.token,
        );

        const pending = await authStore.checkPendingInvitation();
        if (pending) {
            await router.replace(
                `/invitations/${pending.uuid}?token=${encodeURIComponent(pending.token)}`,
            );
            return;
        }

        if (decision === "accept" && response.data?.team_slug) {
            await router.replace(`/t/${response.data.team_slug}/projects`);
            return;
        }

        await router.replace("/teams");
    } catch {
        error.value = "Unable to process this invitation. Please try again.";
    } finally {
        isSubmitting.value = false;
    }
};

const handleLogout = async (): Promise<void> => {
    await authStore.logout();
    await router.replace(
        `/login?invite=1&redirect=${encodeURIComponent(route.fullPath)}`,
    );
};

onMounted(async () => {
    await loadInvitation();
});
</script>

<style scoped>
.invitation-page {
    display: flex;
    justify-content: center;
    padding: 3rem 1.5rem;
}

.invitation-card {
    width: min(520px, 100%);
}

.loading-state {
    display: flex;
    justify-content: center;
    padding: 2rem 0;
}

.error-message {
    margin-bottom: 1rem;
}

.summary {
    margin: 0 0 0.75rem 0;
    line-height: 1.5;
}

.role-summary {
    margin: 0 0 1.5rem 0;
    color: var(--p-text-muted-color);
    font-size: 0.9375rem;
    line-height: 1.5;
}

.actions {
    display: flex;
    justify-content: flex-end;
    gap: 0.75rem;
    flex-wrap: wrap;
}
</style>
