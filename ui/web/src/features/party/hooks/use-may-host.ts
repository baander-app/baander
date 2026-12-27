import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useUserSetting } from '@/features/settings/hooks/use-user-settings'

/** The user setting a super admin turns off for a user who may not start parties. */
export const MAY_HOST_PARTIES = 'party.may_host'

/**
 * The signed-in user's permission to start parties, and whether it is known. A guest account never
 * hosts, whatever the setting reads, as the server decides.
 */
export function useHostingPermission() {
  const guest = useAuthStore((state) => state.user?.guest === true)
  const setting = useUserSetting(MAY_HOST_PARTIES)
  const read = guest || setting.data !== undefined

  return {
    mayHost: !guest && setting.data?.value === true,
    isPending: !read && setting.isPending,
    isError: !read && setting.isError,
    refetch: setting.refetch,
  }
}

/** Whether the signed-in user may start parties; false until their settings are read. */
export function useMayHostParties(): boolean {
  return useHostingPermission().mayHost
}
