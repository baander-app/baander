import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useCallback, useState } from 'react'
import { isAxiosError } from 'axios'
import { toast } from 'sonner'
import { useTranslation } from '@/shared/i18n'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { guardMutationCallbacks } from '@/shared/live/ownership'
import { useExtendGuest, useUsers, useToggleUser, type GuestExtension } from '../hooks/use-users'
import { type AdminUser, type AdminUserListParams } from '../api/user-admin-api'
import { useAdminCheck } from '@/features/auth/hooks/use-admin-check'
import { useGetAdminSettingsIndex } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { Select, SelectTrigger, SelectValue, SelectContent, SelectItem } from '@/shared/components/ui/select'
import { StatusDot } from '@/shared/components/status-dot'
import { GuestBadge, RoleBadge } from '../components/users/RoleBadge'
import { UserRowActions } from '../components/users/UserRowActions'
import { CreateUserDialog } from '../components/users/CreateUserDialog'
import { EditUserDialog } from '../components/users/EditUserDialog'
import { AssignRolesDialog } from '../components/users/AssignRolesDialog'
import { LibraryAccessDialog } from '../components/users/LibraryAccessDialog'
import { ResetPasswordDialog } from '../components/users/ResetPasswordDialog'
import { DeleteUserDialog } from '../components/users/DeleteUserDialog'
import { CreateGuestDialog } from '../components/users/CreateGuestDialog'
import { GuestSetupLinkDialog } from '../components/users/GuestSetupLinkDialog'

type ActiveDialog =
  | { type: 'edit'; user: AdminUser }
  | { type: 'roles'; user: AdminUser }
  | { type: 'libraries'; user: AdminUser; trigger: HTMLElement | null }
  | { type: 'password'; user: AdminUser }
  | { type: 'delete'; user: AdminUser }
  | { type: 'setup-link'; user: AdminUser }
  | null

const PAGE_SIZE = 50
const CAN_CREATE_USERS = 'admin.can_create_users'

const Container = styled.div`
  display: flex;
  flex-direction: column;
  gap: 1rem;
  padding: 1.5rem;
`

const HeaderRow = styled.div`
  display: flex;
  justify-content: flex-end;
  gap: 1rem;
`

const FilterRow = styled.div`
  flex-wrap: wrap;
  display: flex;
  align-items: center;
  gap: 1rem;
`

const PaginationRow = styled.nav`
  flex-wrap: wrap;
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 1rem;
`

const UserCount = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
  margin-left: auto;
`

const DividerStack = styled.div`
  overflow-x: auto;
  & > div { min-width: 42rem; }
  & > div + div {
    border-top: 1px solid var(--color-border);
  }
`

const ColumnHeader = styled.div`
  display: grid;
  grid-template-columns: 1fr 1fr 200px 100px 140px 40px;
  gap: 0.75rem;
  padding: 0 0.5rem;
  padding-top: 0.375rem;
  padding-bottom: 0.375rem;
`

const ColLabel = styled.span`
  ${textRole('label', { dense: true })}
  color: var(--color-muted-foreground);
`

const UserRow = styled.div`
  display: grid;
  grid-template-columns: 1fr 1fr 200px 100px 140px 40px;
  align-items: center;
  gap: 0.75rem;
  padding: 0 0.5rem;
  padding-top: 0.5rem;
  padding-bottom: 0.5rem;
  ${textRole('body-sm')}
  transition: background-color 100ms ease-out;

  &:hover {
    background: color-mix(in srgb, var(--color-highlight) 20%, transparent);
  }
`

const EmailCell = styled.span`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  ${textRole('mono-sm')}
`

const NoEmail = styled.span`
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

const NameCell = styled(ContentText)`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const RolesCell = styled.div`
  display: flex;
  gap: 0.25rem;
  flex-wrap: wrap;
`

const DateCell = styled.span`
  ${textRole('mono-sm', { dense: true })}
  color: var(--color-muted-foreground);
`

const SkeletonRow = styled.div`
  height: 2.5rem;
  border-radius: var(--radius-md);
  background: var(--color-muted);
  animation: pulse 2s cubic-bezier(0.4, 0, 0.6, 1) infinite;

  @keyframes pulse {
    0%, 100% { opacity: 1; }
    50% { opacity: 0.5; }
  }
`

const SkeletonStack = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
`

const EmptyState = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.75rem;
  padding: 3rem 0;
  text-align: center;
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

export function AdminUsersPage() {
  const { t } = useTranslation()
  const [roleFilter, setRoleFilter] = useState<string>('')
  const [statusFilter, setStatusFilter] = useState<string>('')
  const [offset, setOffset] = useState(0)
  const [showCreate, setShowCreate] = useState(false)
  const [showCreateGuest, setShowCreateGuest] = useState(false)
  const [activeDialog, setActiveDialog] = useState<ActiveDialog>(null)

  const toggleUser = useToggleUser()
  const extendGuest = useExtendGuest()
  const { isSuperAdmin } = useAdminCheck()
  // Super admins may always create users; other admins only while the server setting allows it.
  const { data: settings } = useGetAdminSettingsIndex({ query: { enabled: !isSuperAdmin } })
  const canCreateUsers = isSuperAdmin
    || settings?.data?.find((setting) => setting.key === CAN_CREATE_USERS)?.value === true

  const params: AdminUserListParams = { limit: PAGE_SIZE, offset }
  if (roleFilter) params.role = roleFilter
  if (statusFilter === 'active') params.disabled = false
  if (statusFilter === 'disabled') params.disabled = true

  const { data, error, isPending: isLoading, isFetching, isError, refetch } = useUsers(params)
  // admin.can_view_users is enforced by the list endpoint, so its 403 is the source of truth.
  const listDenied = isAxiosError(error) && error.response?.status === 403
  const users = isError ? [] : data?.data ?? []
  const meta = isError ? undefined : data?.meta
  const total = meta?.total
  const limit = meta?.limit ?? PAGE_SIZE

  // Mutations can remove the last result on a page or shrink the filtered list.
  if (total !== undefined && offset > 0 && offset >= total) {
    setOffset(Math.max(0, Math.floor((total - 1) / limit) * limit))
  }
  const activeUser = activeDialog ? users.find(user => user.publicId === activeDialog.user.publicId) ?? activeDialog.user : null

  const closeSetupLink = useCallback((open: boolean) => {
    if (!open) setActiveDialog((current) => (current?.type === 'setup-link' ? null : current))
  }, [])

  const extend = (extension: GuestExtension) => {
    extendGuest.mutate(extension, guardMutationCallbacks({
      onError: (error: unknown) => {
        toast.error(t('admin.users.actions.extendFailed', { reason: parseApiError(error, t('admin.unknownError')).message }))
      },
    }))
  }

  return (
    <Container>
      {canCreateUsers && (
        <HeaderRow>
          {isSuperAdmin && (
            <Button size="sm" variant="outline" onClick={() => setShowCreateGuest(true)}>
              {t('admin.users.createGuest')}
            </Button>
          )}
          <Button size="sm" onClick={() => setShowCreate(true)}>
            Create User
          </Button>
        </HeaderRow>
      )}

      {listDenied ? (
        <EmptyState>
          Admins cannot view the user list on this server. A super admin can allow it in Settings.
        </EmptyState>
      ) : (
        <>
          {/* Filters */}
          <FilterRow>
            <Select value={roleFilter || '_all'} onValueChange={(v) => { setRoleFilter(v === '_all' ? '' : v); setOffset(0) }}>
              <SelectTrigger aria-label="Filter by role" style={{ height: '1.75rem', width: '8rem' }}>
                <SelectValue placeholder="All Roles" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="_all">All Roles</SelectItem>
                <SelectItem value="ROLE_USER">User</SelectItem>
                <SelectItem value="ROLE_ADMIN">Admin</SelectItem>
                <SelectItem value="ROLE_SUPER_ADMIN">Super Admin</SelectItem>
              </SelectContent>
            </Select>
            <Select value={statusFilter || '_all'} onValueChange={(v) => { setStatusFilter(v === '_all' ? '' : v); setOffset(0) }}>
              <SelectTrigger aria-label="Filter by status" style={{ height: '1.75rem', width: '8rem' }}>
                <SelectValue placeholder="All Status" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="_all">All Status</SelectItem>
                <SelectItem value="active">Active</SelectItem>
                <SelectItem value="disabled">Disabled</SelectItem>
              </SelectContent>
            </Select>
            <UserCount>
              {meta ? `${meta.total} user${meta.total !== 1 ? 's' : ''}` : ''}
            </UserCount>
          </FilterRow>

          {/* Table */}
          {isError ? (
            <EmptyState role="alert">
              <p>Unable to load users.</p>
              <Button size="sm" onClick={() => refetch()} disabled={isFetching}>Retry</Button>
            </EmptyState>
          ) : isLoading ? (
            <SkeletonStack>
              {Array.from({ length: 5 }).map((_, i) => (
                <SkeletonRow key={i} />
              ))}
            </SkeletonStack>
          ) : users.length === 0 ? (
            <EmptyState>No users found.</EmptyState>
          ) : (
            <DividerStack>
              <ColumnHeader>
                <ColLabel>Email</ColLabel>
                <ColLabel>Name</ColLabel>
                <ColLabel>Roles</ColLabel>
                <ColLabel>Status</ColLabel>
                <ColLabel>Created</ColLabel>
                <span />
              </ColumnHeader>
              {users.map((user) => (
                <UserRow key={user.publicId}>
                  {user.email === null
                    ? <NoEmail>{t('admin.users.noEmail')}</NoEmail>
                    : <EmailCell>{user.email}</EmailCell>}
                  <NameCell textRole="body-sm" text={user.name} />
                  <RolesCell>
                    {user.roles.map((role) => (
                      <RoleBadge key={role} role={role} />
                    ))}
                    {user.guest && <GuestBadge expiresAt={user.guestExpiresAt} />}
                  </RolesCell>
                  <StatusDot color={user.disabled ? 'red' : 'green'} label={user.disabled ? 'Disabled' : 'Active'} />
                  <DateCell>
                    {new Date(user.createdAt).toLocaleDateString()}
                  </DateCell>
                  <UserRowActions
                    user={user}
                    canManage={isSuperAdmin}
                    onEdit={() => setActiveDialog({ type: 'edit', user })}
                    onAssignRoles={() => setActiveDialog({ type: 'roles', user })}
                    onLibraryAccess={(trigger) => setActiveDialog({ type: 'libraries', user, trigger })}
                    onResetPassword={() => setActiveDialog({ type: 'password', user })}
                    onToggle={() => toggleUser.mutate({ id: user.publicId, disabled: user.disabled })}
                    onDelete={() => setActiveDialog({ type: 'delete', user })}
                    onExtendGuest={(expiry) => extend({ id: user.publicId, expiry })}
                    onNewSetupLink={() => setActiveDialog({ type: 'setup-link', user })}
                  />
                </UserRow>
              ))}
            </DividerStack>
          )}

          <PaginationRow aria-label="Users pagination">
            <UserCount aria-live="polite">
              {meta && users.length > 0 ? `${meta.offset + 1}–${meta.offset + users.length} of ${meta.total}` : ''}
            </UserCount>
            <Button size="sm" variant="outline" disabled={isFetching || offset === 0}
              onClick={() => setOffset(Math.max(0, offset - limit))}>Previous</Button>
            <Button size="sm" variant="outline"
              disabled={isFetching || !meta || meta.offset + meta.limit >= meta.total}
              onClick={() => { if (meta) setOffset(meta.offset + meta.limit) }}>Next</Button>
          </PaginationRow>
        </>
      )}

      {/* Dialogs */}
      <CreateUserDialog open={showCreate} onOpenChange={setShowCreate} canAssignRoles={isSuperAdmin} />
      <CreateGuestDialog open={showCreateGuest} onOpenChange={setShowCreateGuest} />
      <GuestSetupLinkDialog
        user={activeUser}
        open={activeDialog?.type === 'setup-link'}
        onOpenChange={closeSetupLink}
      />
      <EditUserDialog
        user={activeUser}
        open={activeDialog?.type === 'edit'}
        onOpenChange={(v) => { if (!v) setActiveDialog(null) }}
      />
      <AssignRolesDialog
        user={activeUser}
        open={activeDialog?.type === 'roles'}
        onOpenChange={(v) => { if (!v) setActiveDialog(null) }}
      />
      <LibraryAccessDialog
        user={activeUser}
        open={activeDialog?.type === 'libraries'}
        onOpenChange={(v) => { if (!v) setActiveDialog(null) }}
        returnFocusTo={activeDialog?.type === 'libraries' ? activeDialog.trigger : null}
      />
      <ResetPasswordDialog
        user={activeUser}
        open={activeDialog?.type === 'password'}
        onOpenChange={(v) => { if (!v) setActiveDialog(null) }}
      />
      <DeleteUserDialog
        user={activeUser}
        open={activeDialog?.type === 'delete'}
        onOpenChange={(v) => { if (!v) setActiveDialog(null) }}
      />
    </Container>
  )
}
