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
import { DOWNLOAD_MAX_QUALITY, useChangeUserSetting, useUserSettings } from '../../hooks/use-users'

/** The highest download resolution cap in a user's action menu; only a super admin sees it. */
export function DownloadMaxQualityItem({ userId }: { userId: string }) {
  const { t } = useTranslation()
  const settings = useUserSettings(userId)
  const changeSetting = useChangeUserSetting()
  const setting = settings.data?.find((candidate) => candidate.key === DOWNLOAD_MAX_QUALITY)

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
      await changeSetting.mutateAsync({ id: userId, key: DOWNLOAD_MAX_QUALITY, action: 'set', value })
    } catch (error: unknown) {
      if (!isCurrentOwnership(stamp)) return
      toast.error(t('admin.users.actions.downloadFailed', {
        reason: parseApiError(error, t('admin.unknownError')).message,
      }))
    }
  }

  const current = setting === undefined ? '' : String(setting.value)
  const options = setting?.options ?? []

  return (
    <DropdownMenuSub>
      <DropdownMenuSubTrigger
        disabled={setting === undefined || changeSetting.isPending}
        aria-busy={setting === undefined || changeSetting.isPending}
      >
        {t('admin.users.actions.maxDownloadQuality')}
      </DropdownMenuSubTrigger>
      <DropdownMenuSubContent>
        <DropdownMenuRadioGroup value={current} onValueChange={(value) => { void change(value) }}>
          {options.map((option) => (
            <DropdownMenuRadioItem key={String(option.value)} value={String(option.value)}>
              {option.label}
            </DropdownMenuRadioItem>
          ))}
        </DropdownMenuRadioGroup>
      </DropdownMenuSubContent>
    </DropdownMenuSub>
  )
}
