import { toast } from 'sonner'
import { useTranslation } from '@/shared/i18n'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { DropdownMenuCheckboxItem, DropdownMenuItem } from '@/shared/components/ui/dropdown-menu'
import { DOWNLOAD_ALLOWED, useChangeUserSetting, useUserSettings } from '../../hooks/use-users'

/**
 * The "May download" toggle in a user's action menu. It says that files already on devices stay,
 * and reads the user's settings when the menu opens; the menu stays open on a toggle so the
 * stored value shows.
 */
export function DownloadPermissionItem({ userId }: { userId: string }) {
  const { t } = useTranslation()
  const settings = useUserSettings(userId)
  const changeSetting = useChangeUserSetting()
  const permission = settings.data?.find((setting) => setting.key === DOWNLOAD_ALLOWED)

  if (settings.isError && permission === undefined) {
    return (
      <DropdownMenuItem
        onSelect={(event) => {
          event.preventDefault()
          settings.refetch()
        }}
      >
        {t('admin.users.actions.downloadLoadFailed')}
      </DropdownMenuItem>
    )
  }

  const change = async (allowed: boolean) => {
    const stamp = captureOwnership()
    try {
      await changeSetting.mutateAsync({ id: userId, key: DOWNLOAD_ALLOWED, action: 'set', value: allowed })
    } catch (error: unknown) {
      if (!isCurrentOwnership(stamp)) return
      toast.error(t('admin.users.actions.downloadFailed', {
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
      {t('admin.users.actions.mayDownload')}
    </DropdownMenuCheckboxItem>
  )
}
