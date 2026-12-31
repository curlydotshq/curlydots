<template>
  <AppPage title="Members">
    <template v-if="canInvite" #actions>
      <Button label="Invite member" icon="pi pi-user-plus" @click="showInviteModal = true" />
    </template>

    <div v-if="membersStore.isLoading" class="page-state">
      <ProgressSpinner />
    </div>

    <div v-else-if="membersStore.error" class="page-state" role="alert">
      <p>{{ membersStore.error }}</p>
      <Button label="Retry" severity="secondary" @click="loadMembers" />
    </div>

    <div v-else>
      <section>
        <div class="section-bar">
          <h2>Members</h2>
          <span class="count">{{ membersStore.members.length }}</span>
        </div>
        <div v-if="membersStore.members.length === 0" class="page-state">
            <p>No members yet.</p>
        </div>
        <div v-else class="row-list">
          <div v-for="member in membersStore.members" :key="member.id">
              <div class="main">
              <h3>{{ member.name }}</h3>
              <p>{{ member.email }}</p>
            </div>
            <div class="actions">
              <Tag :value="member.role" severity="secondary" />
              <Button
                v-if="canEditMemberRole(member)"
                label="Edit role"
                :aria-label="`Edit role for ${member.name}`"
                size="small"
                severity="secondary"
                text
                @click="openMemberRoleModal(member)"
              />
              <Button
                v-if="canRemoveMember(member)"
                label="Remove"
                size="small"
                severity="danger"
                text
                @click.stop="confirmRemove(member)"
              />
              <Button
                v-if="member.id === currentUserId && member.role !== 'owner'"
                label="Leave team"
                size="small"
                severity="danger"
                text
                @click.stop="showLeaveDialog = true"
              />
            </div>
          </div>
        </div>
      </section>

      <section>
        <div class="section-bar">
          <h2>Invitations</h2>
          <span class="count">{{
                        membersStore.invitations.length
          }}</span>
        </div>
        <div v-if="membersStore.invitations.length === 0" class="page-state">
            <p>No pending invitations.</p>
        </div>
        <div v-else class="row-list">
          <div v-for="invitation in membersStore.invitations" :key="invitation.uuid">
              <div class="main">
              <h3>{{ invitation.email }}</h3>
              <p>Invited by {{ invitation.invited_by }}</p>
            </div>
            <div class="actions">
              <Tag :value="invitation.role" severity="secondary" />
              <Button
                v-if="canInvite"
                label="Resend"
                :loading="resending.has(invitation.uuid)"
                :disabled="resending.has(invitation.uuid)"
                size="small"
                severity="secondary"
                text
                @click.stop="handleResend(invitation.uuid)"
              />
              <Button
                v-if="canDeleteInvitation"
                label="Revoke"
                :disabled="resending.has(invitation.uuid)"
                size="small"
                severity="danger"
                text
                @click.stop="confirmDeleteInvitation(invitation)"
              />
            </div>
          </div>
        </div>
      </section>
      <section aria-labelledby="roles-heading">
        <div class="section-bar">
          <h2 id="roles-heading">Roles &amp; permissions</h2>
        </div>
        <TeamRolesStrip :billing-enabled="billingEnabled" :current-role="currentTeamRole" />
      </section>
    </div>

    <InviteMemberModal v-model:visible="showInviteModal" :invite="handleInvite" :billing-enabled="billingEnabled" />
    <UpdateMemberRoleModal
      :visible="showUpdateRoleModal"
      :member="selectedMemberForRoleUpdate"
      :is-submitting="isUpdatingRole"
      :error="updateRoleError"
      :billing-enabled="billingEnabled"
      @update:visible="setUpdateRoleModalVisible"
      @save="handleRoleUpdate"
    />

    <LeaveTeamDialog
      v-model:visible="showLeaveDialog"
      :team-slug="teamSlug"
      :team-name="teamsStore.currentTeam?.name ?? 'this team'"
    />

    <Dialog v-model:visible="showRemoveDialog" modal header="Remove member" :style="{ width: '26rem' }">
      <p class="dialog-description">
        Remove <strong>{{ selectedMember?.name }}</strong> from this team? They will lose access immediately.
      </p>
      <template #footer>
        <div class="dialog-footer">
          <Button label="Cancel" severity="secondary" text @click="closeRemoveDialog" />
          <Button label="Remove" severity="danger" :loading="isRemoving" :disabled="isRemoving" @click="handleRemove" />
        </div>
      </template>
    </Dialog>

    <Dialog v-model:visible="showInvitationDeleteDialog" modal header="Revoke invitation" :style="{ width: '26rem' }">
      <p class="dialog-description">
        Revoke the invitation for <strong>{{ selectedInvitation?.email }}</strong
        >? The invitee will no longer be able to join.
      </p>
      <template #footer>
        <div class="dialog-footer">
          <Button label="Cancel" severity="secondary" text @click="closeInvitationDeleteDialog" />
          <Button
            label="Revoke"
            severity="danger"
            :loading="isDeletingInvitation"
            :disabled="isDeletingInvitation"
            @click="handleDeleteInvitation"
          />
        </div>
      </template>
    </Dialog>
  </AppPage>
</template>

<script setup lang="ts">
import AppPage from "../../../components/AppPage.vue";
import { computed, watch, ref } from "vue";
import { useRoute } from "vue-router";
import Button from "primevue/button";
import Dialog from "primevue/dialog";
import { useToast } from "primevue/usetoast";
import Tag from "primevue/tag";
import ProgressSpinner from "primevue/progressspinner";
import InviteMemberModal from "../components/InviteMemberModal.vue";
import TeamRolesStrip from "../components/TeamRolesStrip.vue";
import LeaveTeamDialog from "../components/LeaveTeamDialog.vue";
import UpdateMemberRoleModal from "../components/UpdateMemberRoleModal.vue";
import type { TeamRole } from "../logic/roles";
import useAuthStore from "../../auth/stores/auth";
import useMembersStore from "../stores/members";
import useTeamsStore from "../stores/teams";
import type { StoreInvitationPayload, UpdateMemberRolePayload } from "../api/members";
import type { TeamInvitation, TeamMember } from "../types";

const route = useRoute();
const toast = useToast();
const notify = (summary: string, severity: "success" | "error" = "success") => {
    toast.add({ summary, severity, life: 3500 });
};
const resending = ref(new Set<string>());
const membersStore = useMembersStore();
const authStore = useAuthStore();
const teamsStore = useTeamsStore();

const showInviteModal = ref(false);
const showRemoveDialog = ref(false);
const showLeaveDialog = ref(false);
const showInvitationDeleteDialog = ref(false);
const showUpdateRoleModal = ref(false);
const isRemoving = ref(false);
const isDeletingInvitation = ref(false);
const isUpdatingRole = ref(false);
const updateRoleError = ref<string | null>(null);
const selectedMember = ref<TeamMember | null>(null);
const selectedInvitation = ref<TeamInvitation | null>(null);
const selectedMemberForRoleUpdate = ref<TeamMember | null>(null);

const teamSlug = computed(() =>
    typeof route.params.teamSlug === "string" ? route.params.teamSlug : "",
);

const billingEnabled = computed(() => authStore.user?.billing_enabled === true);
// The member list is fetched on every visit, so it stays right when someone else changes this user's role
const currentTeamRole = computed<TeamRole | undefined>(
    () => membersStore.members.find((member) => member.id === currentUserId.value)?.role,
);
const canInvite = computed(() => teamsStore.currentTeam?.role === "owner");
const canRemove = computed(() =>
    ["owner", "admin"].includes(teamsStore.currentTeam?.role ?? ""),
);
const canDeleteInvitation = computed(() => canRemove.value);
const currentUserId = computed(() => authStore.user?.public_id ?? "");

const loadMembers = async (): Promise<void> => {
    if (!teamSlug.value) {
        return;
    }
    await membersStore.fetchMembers(teamSlug.value);
};

const handleInvite = async (payload: StoreInvitationPayload): Promise<void> => {
    if (!teamSlug.value) {
        return;
    }
    await membersStore.inviteMember(teamSlug.value, payload);
    notify("Invitation sent");
};

const handleResend = async (invitationUuid: string): Promise<void> => {
    if (!teamSlug.value) {
        return;
    }
    resending.value.add(invitationUuid);
    try {
        await membersStore.resendInvitation(teamSlug.value, invitationUuid);
        notify("Invitation resent");
    } catch {
        notify("Failed to resend invitation.", "error");
    } finally {
        resending.value.delete(invitationUuid);
    }
};

const confirmDeleteInvitation = (invitation: TeamInvitation): void => {
    selectedInvitation.value = invitation;
    showInvitationDeleteDialog.value = true;
};

const closeInvitationDeleteDialog = (): void => {
    showInvitationDeleteDialog.value = false;
    selectedInvitation.value = null;
};

const handleDeleteInvitation = async (): Promise<void> => {
    if (!teamSlug.value || !selectedInvitation.value) {
        return;
    }

    isDeletingInvitation.value = true;

    try {
        const message = await membersStore.deleteInvitation(teamSlug.value, selectedInvitation.value.uuid);
        notify(message);
        closeInvitationDeleteDialog();
    } catch {
        notify("Failed to revoke invitation.", "error");
    } finally {
        isDeletingInvitation.value = false;
    }
};

const canRemoveMember = (member: TeamMember): boolean =>
    canRemove.value && member.id !== currentUserId.value && member.role !== "owner";

const canEditMemberRole = (member: TeamMember): boolean =>
    canRemove.value && member.id !== currentUserId.value && member.role !== "owner";

const openMemberRoleModal = (member: TeamMember): void => {
    if (!canEditMemberRole(member)) {
        return;
    }

    selectedMemberForRoleUpdate.value = member;
    updateRoleError.value = null;
    showUpdateRoleModal.value = true;
};

const closeMemberRoleModal = (): void => {
    showUpdateRoleModal.value = false;
    selectedMemberForRoleUpdate.value = null;
};

const setUpdateRoleModalVisible = (visible: boolean): void => {
    if (visible) {
        showUpdateRoleModal.value = true;
        return;
    }

    closeMemberRoleModal();
};

const handleRoleUpdate = async (role: UpdateMemberRolePayload["role"]): Promise<void> => {
    if (!teamSlug.value || !selectedMemberForRoleUpdate.value) {
        return;
    }

    isUpdatingRole.value = true;
    updateRoleError.value = null;

    try {
        const message = await membersStore.updateMemberRole(
            teamSlug.value,
            selectedMemberForRoleUpdate.value.id,
            { role },
        );
        notify(message);
        closeMemberRoleModal();
    } catch {
        updateRoleError.value = "Failed to update member role.";
    } finally {
        isUpdatingRole.value = false;
    }
};

const confirmRemove = (member: TeamMember): void => {
    selectedMember.value = member;
    showRemoveDialog.value = true;
};

const closeRemoveDialog = (): void => {
    showRemoveDialog.value = false;
    selectedMember.value = null;
};

const handleRemove = async (): Promise<void> => {
    if (!teamSlug.value || !selectedMember.value) {
        return;
    }

    isRemoving.value = true;

    try {
        const message = await membersStore.removeMember(teamSlug.value, selectedMember.value.id);
        notify(message);
        closeRemoveDialog();
    } catch {
        notify("Failed to remove member.", "error");
    } finally {
        isRemoving.value = false;
    }
};

watch(teamSlug, loadMembers, { immediate: true });
</script>

<style scoped>
.actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.75rem;
}

.dialog-description {
  margin: 0;
}

.dialog-footer {
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
}
</style>
