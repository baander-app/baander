import { toast } from 'sonner'
import { useTranslation } from '@/shared/i18n'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { DropdownMenuCheckboxItem, DropdownMenuItem } from '@/shared/components/ui/dropdown-menu'
import { MAY_HOST_PARTIES, useChangeUserSetting, useUserSettings } from '../../hooks/use-users'

/**
 * The "May host parties" toggle in a user's action menu. It reads the user's settings when the
 * menu opens, and the menu stays open on a toggle so the stored value shows.
 */
export function HostingPermissionItem({ userId }: { userId: string }) {
  const { t } = useTranslation()
  const settings = useUserSettings(userId)
  const changeSetting = useChangeUserSetting()
  const permission = settings.data?.find((setting) => setting.key === MAY_HOST_PARTIES)

  if (settings.isError && permission === undefined) {
    return (
      <DropdownMenuItem
        onSelect={(event) => {
          event.preventDefault()
          settings.refetch()
        }}
      >
        {t('admin.users.actions.hostingLoadFailed')}
      </DropdownMenuItem>
    )
  }

  const change = async (mayHost: boolean) => {
    const stamp = captureOwnership()
    try {
      await changeSetting.mutateAsync({ id: userId, key: MAY_HOST_PARTIES, action: 'set', value: mayHost })
    } catch (error: unknown) {
      if (!isCurrentOwnership(stamp)) return
      toast.error(t('admin.users.actions.hostingFailed', {
        reason: parseApiError(error, t('admin.unknownError')).message,
      }))
    }
  }

  return (
    <DropdownMenuCheckboxItem
      checked={permission?.value === true}
      disabled={permission === undefined || changeSetting.isPending}
      aria-busy={permission === undefined || changeSetting.isPending}
      onSelect={(event) => event.preventDefault()}
      onCheckedChange={change}
    >
      {t('admin.users.actions.mayHost')}
    </DropdownMenuCheckboxItem>
  )
}
