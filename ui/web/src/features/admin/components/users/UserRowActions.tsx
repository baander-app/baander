import { useRef } from 'react'
import { useTranslation } from '@/shared/i18n'
import {
  AdminExtendGuestRequestExpiry,
  type AdminExtendGuestRequestExpiry as GuestExtension,
} from '@/shared/api-client/gen/endpoints'
import { type AdminUser } from '../../api/user-admin-api'
import { Button } from '@/shared/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuSub,
  DropdownMenuSubContent,
  DropdownMenuSubTrigger,
  DropdownMenuTrigger,
} from '@/shared/components/ui/dropdown-menu'
import { Eye, MoreHorizontal, ShieldAlert, Trash2, KeyRound, UserCog } from 'lucide-react'
import { DownloadMaxActiveItem } from './DownloadMaxActiveItem'
import { DownloadMaxQualityItem } from './DownloadMaxQualityItem'
import { DownloadPermissionItem } from './DownloadPermissionItem'
import { HostingPermissionItem } from './HostingPermissionItem'

const GUEST_EXTENSIONS = Object.values(AdminExtendGuestRequestExpiry)

interface UserRowActionsProps {
  user: AdminUser
  /** Only super admins may change users; other admins can only view them. */
  canManage: boolean
  onEdit: () => void
  onAssignRoles: () => void
  /** Receives the menu trigger, so the dialog it opens can return focus to it. */
  onLibraryAccess: (trigger: HTMLElement | null) => void
  onResetPassword: () => void
  onToggle: () => void
  onDelete: () => void
  /** Extends a guest account by the chosen time, or removes its expiry. */
  onExtendGuest: (extension: GuestExtension) => void
  onNewSetupLink: () => void
}

export function UserRowActions({
  user,
  canManage,
  onEdit,
  onAssignRoles,
  onLibraryAccess,
  onResetPassword,
  onToggle,
  onDelete,
  onExtendGuest,
  onNewSetupLink,
}: UserRowActionsProps) {
  const { t } = useTranslation()
  const triggerRef = useRef<HTMLButtonElement>(null)

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button
          ref={triggerRef}
          variant="ghost"
          size="icon-xs"
          aria-label={t('admin.users.actions.menu', { name: user.email ?? user.name })}
        >
          <MoreHorizontal size={14} />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        {canManage ? (
          <>
            <DropdownMenuItem onSelect={onEdit}>
              <UserCog size={14} /> {t('admin.users.actions.edit')}
            </DropdownMenuItem>
            <DropdownMenuItem onSelect={onAssignRoles}>
              <ShieldAlert size={14} /> {t('admin.users.actions.assignRoles')}
            </DropdownMenuItem>
            <DropdownMenuItem onSelect={() => onLibraryAccess(triggerRef.current)}>
              {t('admin.users.actions.libraryAccess')}
            </DropdownMenuItem>
            <DropdownMenuItem onSelect={onResetPassword}>
              <KeyRound size={14} /> {t('admin.users.actions.resetPassword')}
            </DropdownMenuItem>
            {user.guest ? (
              <>
                <DropdownMenuSub>
                  <DropdownMenuSubTrigger>{t('admin.users.actions.extend')}</DropdownMenuSubTrigger>
                  <DropdownMenuSubContent>
                    {GUEST_EXTENSIONS.map((extension) => (
                      <DropdownMenuItem key={extension} onSelect={() => onExtendGuest(extension)}>
                        {t(`admin.users.actions.extendBy.${extension}`)}
                      </DropdownMenuItem>
                    ))}
                  </DropdownMenuSubContent>
                </DropdownMenuSub>
                <DropdownMenuItem onSelect={onNewSetupLink}>
                  {t('admin.users.actions.newSetupLink')}
                </DropdownMenuItem>
              </>
            ) : (
              <>
                <HostingPermissionItem userId={user.publicId} />
                <DownloadPermissionItem userId={user.publicId} />
                <DownloadMaxQualityItem userId={user.publicId} />
                <DownloadMaxActiveItem userId={user.publicId} />
              </>
            )}
            <DropdownMenuItem onSelect={onToggle}>
              {user.disabled ? t('admin.users.actions.enable') : t('admin.users.actions.disable')}
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem variant="destructive" onSelect={onDelete}>
              <Trash2 size={14} /> {t('admin.users.actions.delete')}
            </DropdownMenuItem>
          </>
        ) : (
          <DropdownMenuItem onSelect={onEdit}>
            <Eye size={14} /> {t('admin.users.actions.view')}
          </DropdownMenuItem>
        )}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}
