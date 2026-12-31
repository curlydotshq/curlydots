import type User from "./types"

interface SuperadminRouteMeta {
  superadmin?: unknown
}

/**
 * Only an explicit `true` from the API counts; missing or malformed values never
 * grant access. The API enforces the same rule independently.
 */
const isSuperadminUser = (user: Pick<User, "is_superadmin"> | null | undefined): boolean => user?.is_superadmin === true

/**
 * Returns where to send a user who opens a superadmin-only route without the flag,
 * or null when the navigation may continue.
 */
const superadminRedirect = (meta: SuperadminRouteMeta, user: Pick<User, "is_superadmin"> | null): string | null =>
  meta.superadmin === true && !isSuperadminUser(user) ? "/dashboard" : null

export { isSuperadminUser, superadminRedirect }
