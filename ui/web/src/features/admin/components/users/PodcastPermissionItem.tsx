import { toast } from 'sonner'
import { useTranslation } from '@/shared/i18n'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { DropdownMenuCheckboxItem, DropdownMenuItem } from '@/shared/components/ui/dropdown-menu'
import { MAY_SUBSCRIBE, useChangeUserSetting, useUserSettings } from '../../hooks/use-users'

/**
 * The "May subscribe to podcasts" toggle in a user's action menu. It reads the user's settings when the
 * menu opens, and the menu stays open on a toggle so the stored value shows.
 */
export function PodcastPermissionItem({ userId }: { userId: string }) {
  const { t } = useTranslation()
  const settings = useUserSettings(userId)
  const changeSetting = useChangeUserSetting()
  const permission = settings.data?.find((setting) => setting.key === MAY_SUBSCRIBE)

  if (settings.isError && permission === undefined) {
    return (
      <DropdownMenuItem
        onSelect={(event) => {
          event.preventDefault()
          settings.refetch()
        }}
      >
        {t('admin.users.actions.subscribingLoadFailed')}
      </DropdownMenuItem>
    )
  }

  const change = async (maySubscribe: boolean) => {
    const stamp = captureOwnership()
    try {
      await changeSetting.mutateAsync({ id: userId, key: MAY_SUBSCRIBE, action: 'set', value: maySubscribe })
    } catch (error: unknown) {
      if (!isCurrentOwnership(stamp)) return
      toast.error(t('admin.users.actions.subscribingFailed', {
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
      {t('admin.users.actions.maySubscribe')}
    </DropdownMenuCheckboxItem>
  )
}
