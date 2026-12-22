import { toast } from 'sonner'
import { useTranslation } from '@/shared/i18n'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import {
  DropdownMenuItem,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuSub,
  DropdownMenuSubContent,
  DropdownMenuSubTrigger,
} from '@/shared/components/ui/dropdown-menu'
import { DOWNLOAD_MAX_ACTIVE, useChangeUserSetting, useUserSettings } from '../../hooks/use-users'

const ACTIVE_CAPS = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10]

/** How many downloads a user may have queued, preparing or paused at once; only a super admin sees it. */
export function DownloadMaxActiveItem({ userId }: { userId: string }) {
  const { t } = useTranslation()
  const settings = useUserSettings(userId)
  const changeSetting = useChangeUserSetting()
  const setting = settings.data?.find((candidate) => candidate.key === DOWNLOAD_MAX_ACTIVE)

  if (settings.isError && setting === undefined) {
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

  const change = async (value: string) => {
    const stamp = captureOwnership()
    try {
      await changeSetting.mutateAsync({
        id: userId,
        key: DOWNLOAD_MAX_ACTIVE,
        action: 'set',
        value: Number.parseInt(value, 10),
      })
    } catch (error: unknown) {
      if (!isCurrentOwnership(stamp)) return
      toast.error(t('admin.users.actions.downloadFailed', {
        reason: parseApiError(error, t('admin.unknownError')).message,
      }))
    }
  }

  const current = typeof setting?.value === 'number' ? setting.value : 0
  const caps = ACTIVE_CAPS.includes(current) ? ACTIVE_CAPS : [...ACTIVE_CAPS, current].sort((left, right) => left - right)

  return (
    <DropdownMenuSub>
      <DropdownMenuSubTrigger
        disabled={setting === undefined || changeSetting.isPending}
        aria-busy={setting === undefined || changeSetting.isPending}
      >
        {t('admin.users.actions.maxActiveDownloads')}
      </DropdownMenuSubTrigger>
      <DropdownMenuSubContent>
        <DropdownMenuRadioGroup value={String(current)} onValueChange={(value) => { void change(value) }}>
          {caps.map((cap) => (
            <DropdownMenuRadioItem key={cap} value={String(cap)}>
              {cap === 0 ? t('admin.users.actions.noDownloadLimit') : String(cap)}
            </DropdownMenuRadioItem>
          ))}
        </DropdownMenuRadioGroup>
      </DropdownMenuSubContent>
    </DropdownMenuSub>
  )
}
