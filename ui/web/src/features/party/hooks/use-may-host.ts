import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useUserSetting } from '@/features/settings/hooks/use-user-settings'

/** The user setting a super admin turns off for a user who may not start parties. */
export const MAY_HOST_PARTIES = 'party.may_host'

/**
 * Whether the signed-in user may start parties; false until their settings are read. A guest
 * account never hosts, whatever the setting reads, as the server decides.
 */
export function useMayHostParties(): boolean {
  const guest = useAuthStore((state) => state.user?.guest === true)
  const setting = useUserSetting(MAY_HOST_PARTIES).data?.value
  return !guest && setting === true
}
