import { getAuthMe, type GetAuthMe200Data } from '@/shared/api-client/gen/endpoints'
import { useAuthStore } from '../stores/auth-store'

/**
 * Copies the server's profile of the signed-in user into the auth store.
 *
 * A profile for another account is ignored, such as a response that arrives after a sign-out
 * and a sign-in as someone else. So is the narrower profile a delegated token reads, which the
 * web app's first-party session never receives.
 */
export function applyCurrentUser(resource: GetAuthMe200Data): void {
  const { user, updateUser } = useAuthStore.getState()
  if (user === null || user.publicId !== resource.publicId || !('roles' in resource)) return

  updateUser({
    // A guest account set up without an address has none; the store holds an empty one.
    email: resource.email ?? '',
    name: resource.name,
    emailVerifiedAt: resource.emailVerifiedAt ?? null,
    totpEnabled: resource.totpEnabled,
    hasPassword: resource.hasPassword,
    pendingEmail: resource.pendingEmail ?? null,
    guest: resource.guest,
  })
}

/**
 * Reads the signed-in user's profile and copies it into the auth store. It is a direct request,
 * not a query: a profile query is admitted only by a running live coordinator, and an account
 * that has yet to verify its address runs none.
 */
export async function readCurrentUser(): Promise<void> {
  const me = await getAuthMe()
  if (me.data) applyCurrentUser(me.data)
}
