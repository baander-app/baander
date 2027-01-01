import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import {
  deleteAdminUserSettingsReset,
  getGetAdminUserSettingsIndexQueryKey,
  postAdminUsersCreateGuest,
  postAdminUsersExtendGuest,
  postAdminUsersSetupLink,
  putAdminUserSettingsSet,
  useGetAdminUserSettingsIndex,
  type AdminCreateGuestRequest,
  type AdminExtendGuestRequestExpiry,
  type GetAdminUserSettingsIndex200,
  type GuestSetupLinkResource,
  type SetAdminUserSettingRequest,
} from '@/shared/api-client/gen/endpoints'
import { useAdminMutationTools } from './use-admin-mutation'
import { userAdminApi, type AdminUserListParams } from '../api/user-admin-api'

const USERS_KEY = ['admin-users']

export function useUsers(params?: AdminUserListParams) {
  return useQuery({
    queryKey: [...USERS_KEY, params],
    queryFn: ({ signal }) => userAdminApi.list(params, signal),
  })
}

export function useCreateUser() {
  const live = useAdminMutationTools(['admin-users'])
  return useMutation({
    mutationFn: (payload: Parameters<typeof userAdminApi.create>[0]) => live.run(() => userAdminApi.create(payload)),
    onSuccess: () => live.invalidate(USERS_KEY),
  })
}

export function useUpdateUser() {
  const live = useAdminMutationTools(['admin-users'])
  return useMutation({
    mutationFn: ({ id, ...payload }: { id: string; email?: string; name?: string }) =>
      live.run(() => userAdminApi.update(id, payload)),
    onSuccess: () => live.invalidate(USERS_KEY),
  })
}

export function useDeleteUser() {
  const live = useAdminMutationTools(['admin-users'])
  return useMutation({
    mutationFn: (id: string) => live.run(() => userAdminApi.delete(id)),
    onSuccess: () => live.invalidate(USERS_KEY),
  })
}

export function useAssignRoles() {
  const live = useAdminMutationTools(['admin-users'])
  return useMutation({
    mutationFn: ({ id, roles }: { id: string; roles: string[] }) =>
      live.run(() => userAdminApi.assignRoles(id, roles)),
    onSuccess: () => live.invalidate(USERS_KEY),
  })
}

export function useResetPassword() {
  const live = useAdminMutationTools(['admin-users'])
  return useMutation({
    mutationFn: ({ id, password }: { id: string; password: string }) =>
      live.run(() => userAdminApi.resetPassword(id, password)),
  })
}

export function useToggleUser() {
  const live = useAdminMutationTools(['admin-users'])
  return useMutation({
    mutationFn: ({ id, disabled }: { id: string; disabled: boolean }) => live.run(async () => {
      if (disabled) {
        await userAdminApi.enable(id)
      } else {
        await userAdminApi.disable(id)
      }
    }),
    onSuccess: () => live.invalidate(USERS_KEY),
  })
}

/** A user's settings as administrators see them, including stored values that are no longer allowed. */
export function useUserSettings(id: string) {
  return useGetAdminUserSettingsIndex(id, {
    query: {
      retry: false,
      select: (response) => response.data ?? [],
    },
  })
}

export type UserSettingChange =
  | { id: string; key: string; action: 'set'; value: SetAdminUserSettingRequest['value'] }
  | { id: string; key: string; action: 'reset' }

/** Sets or resets one of a user's settings and stores the setting the server answers with. */
export function useChangeUserSetting() {
  const qc = useQueryClient()
  const live = useAdminMutationTools(['admin-users'])
  return useMutation({
    mutationFn: (change: UserSettingChange) =>
      live.run(() => change.action === 'set'
        ? putAdminUserSettingsSet(change.id, change.key, { value: change.value })
        : deleteAdminUserSettingsReset(change.id, change.key)),
    onSuccess: (response, change) => {
      const setting = response.data
      const queryKey = getGetAdminUserSettingsIndexQueryKey(change.id)
      if (setting) {
        qc.setQueryData<GetAdminUserSettingsIndex200>(queryKey, (current) => current && {
          ...current,
          data: current.data?.map((candidate) => (candidate.key === setting.key ? setting : candidate)),
        })
      }

      return live.invalidate(queryKey)
    },
  })
}

/** The user setting that lets a user start parties; only a super admin changes it. */
export const MAY_HOST_PARTIES = 'party.may_host'

/** Whether the user may subscribe to podcasts, which guests never may. */
export const MAY_SUBSCRIBE = 'podcast.subscribe'

/** Whether the user may download, the highest resolution they may choose, and how many downloads they may have in work. */
export const DOWNLOAD_ALLOWED = 'download.allowed'
export const DOWNLOAD_MAX_QUALITY = 'download.max_quality'
export const DOWNLOAD_MAX_ACTIVE = 'download.max_active'

function setupLinkOf(response: { data?: GuestSetupLinkResource }): GuestSetupLinkResource {
  if (!response.data) throw new Error('The server answered without the setup link.')

  return response.data
}

/**
 * The answer carries a one-time setup link. A cache time of zero drops it from the mutation
 * cache as soon as the dialog that shows it resets the mutation.
 */
const SETUP_LINK_CACHE_TIME = 0

/** Creates a guest account and answers with its setup link. */
export function useCreateGuest() {
  const live = useAdminMutationTools(['admin-users'])
  return useMutation({
    mutationFn: async (request: AdminCreateGuestRequest) =>
      setupLinkOf(await live.run(() => postAdminUsersCreateGuest(request))),
    onSuccess: () => live.invalidate(USERS_KEY),
    gcTime: SETUP_LINK_CACHE_TIME,
  })
}

/** Issues a guest a new setup link; the earlier one stops working and the guest's sign-in methods are removed. */
export function useIssueGuestSetupLink() {
  const live = useAdminMutationTools(['admin-users'])
  return useMutation({
    mutationFn: async (id: string) => setupLinkOf(await live.run(() => postAdminUsersSetupLink(id))),
    onSuccess: () => live.invalidate(USERS_KEY),
    gcTime: SETUP_LINK_CACHE_TIME,
  })
}

export interface GuestExtension {
  id: string
  expiry: AdminExtendGuestRequestExpiry
}

/** Extends a guest account from the later of now and its current expiry, or removes the expiry. */
export function useExtendGuest() {
  const live = useAdminMutationTools(['admin-users'])
  return useMutation({
    mutationFn: ({ id, expiry }: GuestExtension) => live.run(() => postAdminUsersExtendGuest(id, { expiry })),
    onSuccess: () => live.invalidate(USERS_KEY),
  })
}
