import type { TeamInvitationDetail } from "../../teams/types"

interface PendingInvitationSource {
  checkPendingInvitation: () => Promise<TeamInvitationDetail | null>
}

/**
 * The redirect target if it is a path inside the app, otherwise null.
 */
const localPath = (target: unknown): string | null =>
  typeof target === "string" && /^\/(?![/\\])[^\s\\]*$/u.test(target) ? target : null

/**
 * The query that carries a redirect target from one auth page to the next.
 */
const redirectQuery = (target: unknown): { redirect?: string } => {
  const redirect = localPath(target)
  return redirect ? { redirect } : {}
}

/**
 * Where to send a user who just signed in: the page they came for, a pending
 * invitation, or the dashboard.
 */
const postLoginPath = async (redirect: unknown, authStore: PendingInvitationSource): Promise<string> => {
  const target = localPath(redirect)
  if (target) {
    return target
  }

  const pending = await authStore.checkPendingInvitation()
  return pending ? `/invitations/${pending.uuid}?token=${encodeURIComponent(pending.token)}` : "/dashboard"
}

export { localPath, postLoginPath, redirectQuery }
