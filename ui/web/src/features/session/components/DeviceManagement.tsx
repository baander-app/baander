import { useQueryClient } from '@tanstack/react-query'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import { Monitor, Trash2, Loader2, Pencil } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { useDraft } from '@/shared/drafts/use-draft'
import { useLiveCoordinator } from '@/shared/live/context'
import { guardMutationCallbacks, subscribeOwnership } from '@/shared/live/ownership'
import {
  useGetDeviceList,
  usePutDeviceRename,
  useDeleteDeviceForget,
  useGetSignedInDeviceList,
  useDeleteSignedInDeviceRevoke,
  getGetDeviceListQueryKey,
  getGetSignedInDeviceListQueryKey,
  putDeviceRename,
  deleteDeviceForget,
  deleteSignedInDeviceRevoke,
} from '@/shared/api-client/gen/endpoints'
import styled, { keyframes } from 'styled-components'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { CompanionPairing } from './CompanionPairing'

type Device = {
  publicId?: string
  name?: string
  lastUsedAt?: string | null
}

type SignedInDevice = {
  chainId: string
  clientName: string
  deviceName: string
  lastUsedAt: string | null
}

const spin = keyframes`
  from { transform: rotate(0deg); }
  to { transform: rotate(360deg); }
`;

const Stack = styled.div`
  display: flex;
  flex-direction: column;
  gap: 1rem;
`;

const Container = styled.div`
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
  padding: 1rem;
  display: flex;
  flex-direction: column;
  gap: 1rem;
`;

const HeaderText = styled.p`
  ${textRole('body')}
  font-weight: 500;
`;

const Subtext = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`;

const SpinnerIcon = styled(Loader2)`
  animation: ${spin} 1s linear infinite;
  color: var(--color-muted-foreground);
`;

const LoadingWrapper = styled.div`
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1rem 0;
`;

const EmptyState = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.5rem;
  padding: 1.5rem 0;
  text-align: center;
`;

const EmptyIcon = styled(Monitor)`
  color: color-mix(in srgb, var(--color-muted-foreground) 30%, transparent);
`;

const EmptyText = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`;

const DeviceList = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
`;

const DeviceRow = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border);
  padding: 0.5rem 0.75rem;
`;

const DeviceInfo = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
  min-width: 0;
`;

const DeviceIcon = styled(Monitor)`
  flex-shrink: 0;
  color: var(--color-muted-foreground);
`;

const DeviceName = styled(ContentText)`
  font-weight: 500;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`;

const DeviceLastUsed = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`;

const DeviceMeta = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`;

const DeviceActions = styled.div`
  display: flex;
  align-items: center;
  gap: 0.25rem;
`;

const SmallButton = styled(Button).attrs({ size: 'icon', variant: 'ghost' })`
  flex-shrink: 0;
  height: 1.75rem;
  width: 1.75rem;
`;

const IconMuted = styled.span`
  color: var(--color-muted-foreground);
  display: flex;
`;

const TrashIcon = styled(Trash2)`
  color: var(--color-muted-foreground);

  &:hover {
    color: var(--color-destructive);
  }
`;

const DialogSpinnerIcon = styled(Loader2)`
  margin-right: 0.25rem;
  animation: ${spin} 1s linear infinite;
`;

export function DeviceManagement() {
  const queryClient = useQueryClient()
  const coordinator = useLiveCoordinator()
  const { data: devices = [], isPending: isLoading, isSuccess, error } = useGetDeviceList({
    query: {
      select: (res): Device[] => res.data ?? [],
    },
  })

  const refresh = () => coordinator
    ? coordinator.hint(['devices'])
    : queryClient.invalidateQueries({ queryKey: getGetDeviceListQueryKey() })
  const renameDevice = usePutDeviceRename({ mutation: {
    mutationFn: async ({ deviceId, data }) => {
      const release = coordinator?.beginMutation(['devices'])
      try { return await putDeviceRename(deviceId, data) }
      finally {
        release?.()
      }
    },
    onSettled: () => { if (!coordinator) return refresh() },
  } })
  const forgetDevice = useDeleteDeviceForget({ mutation: {
    mutationFn: async ({ deviceId }) => {
      const release = coordinator?.beginMutation(['devices'])
      try { return await deleteDeviceForget(deviceId) }
      finally {
        release?.()
      }
    },
    onSettled: () => { if (!coordinator) return refresh() },
  } })
  const {
    data: signedInDevices = [],
    isPending: isSignedInLoading,
  } = useGetSignedInDeviceList({
    query: {
      select: (res): SignedInDevice[] => res.data ?? [],
    },
  })
  const revokeSignedInDevice = useDeleteSignedInDeviceRevoke({ mutation: {
    mutationFn: async ({ chainId }) => {
      const release = coordinator?.beginMutation(['devices'])
      try { return await deleteSignedInDeviceRevoke(chainId) }
      finally {
        release?.()
      }
    },
    onSettled: () => {
      if (coordinator) {
        coordinator.hint(['devices'])
        return
      }
      queryClient.invalidateQueries({ queryKey: getGetSignedInDeviceListQueryKey() })
    },
  } })

  const [editTarget, setEditTarget] = useState<Device | null>(null)
  const [forgetTarget, setForgetTarget] = useState<Device | null>(null)
  const [revokeTarget, setRevokeTarget] = useState<SignedInDevice | null>(null)
  const draft = useDraft({ identity: editTarget?.publicId ?? '', initialData: { name: editTarget?.name ?? '' } })
  const currentDraft = useRef(draft)
  useEffect(() => { currentDraft.current = draft }, [draft])
  const targetIdentity = useRef(editTarget?.publicId)
  useEffect(() => { targetIdentity.current = editTarget?.publicId }, [editTarget?.publicId])
  const { receive, revokeAccess } = draft
  useEffect(() => subscribeOwnership(revokeAccess), [revokeAccess])
  useEffect(() => {
    const status = (error as { response?: { status?: number } } | null)?.response?.status
    if (status === 401 || status === 403) revokeAccess()
  }, [error, revokeAccess])
  useEffect(() => {
    if (!editTarget || !isSuccess) return
    const current = devices.find(device => device.publicId === editTarget.publicId)
    receive(current ? { name: current.name ?? '' } : null)
  }, [devices, editTarget, isSuccess, receive])

  function handleRename() {
    if (!editTarget?.publicId || !draft.canSave || !draft.values.name.trim()) return
    const trimmed = draft.values.name.trim()
    if (trimmed !== draft.values.name) draft.updateField('name', trimmed)
    const submission = draft.beginSave()
    if (!submission) return
    const identity = editTarget.publicId
    renameDevice.mutate({ deviceId: identity, data: { name: submission.values.name.trim() } }, guardMutationCallbacks({
      onSuccess: () => {
        draft.completeSave(submission)
        if (targetIdentity.current === identity && currentDraft.current.values.name === submission.values.name) setEditTarget(null)
      },
      onError: () => draft.failSave(submission),
    }))
  }

  function handleForget() {
    if (!forgetTarget?.publicId || !devices.some(device => device.publicId === forgetTarget.publicId)) return
    const identity = forgetTarget.publicId
    forgetDevice.mutate({ deviceId: identity }, guardMutationCallbacks({
      onSuccess: () => setForgetTarget(current => current?.publicId === identity ? null : current),
    }))
  }

  function handleRevokeSignedInDevice() {
    if (!revokeTarget?.chainId || !signedInDevices.some(device => device.chainId === revokeTarget.chainId)) return
    const identity = revokeTarget.chainId
    revokeSignedInDevice.mutate({ chainId: identity }, guardMutationCallbacks({
      onSuccess: () => setRevokeTarget(current => current?.chainId === identity ? null : current),
    }))
  }

  return (
    <Stack>
      <Container>
        <div>
          <HeaderText>Devices</HeaderText>
          <Subtext>
            Manage devices linked to your account
          </Subtext>
        </div>

        {isLoading ? (
          <LoadingWrapper>
            <SpinnerIcon size={16} />
          </LoadingWrapper>
        ) : devices.length === 0 ? (
          <EmptyState>
            <EmptyIcon size={24} />
            <EmptyText>No devices registered</EmptyText>
          </EmptyState>
        ) : (
          <DeviceList>
            {devices.map((device) => (
              <DeviceRow key={device.publicId}>
                <DeviceInfo>
                  <DeviceIcon size={14} />
                  <div style={{ minWidth: 0 }}>
                    <DeviceName textRole="body" text={device.name || 'Unknown Device'} element="p" />
                    {device.lastUsedAt && (
                      <DeviceLastUsed>
                        Last used {formatRelative(device.lastUsedAt)}
                      </DeviceLastUsed>
                    )}
                  </div>
                </DeviceInfo>
                <DeviceActions>
                  <SmallButton
                    aria-label={`Rename ${device.name || 'device'}`}
                    onClick={() => { setEditTarget(device) }}
                  >
                    <IconMuted><Pencil size={14} /></IconMuted>
                  </SmallButton>
                  <SmallButton
                    aria-label={`Forget ${device.name || 'device'}`}
                    onClick={() => setForgetTarget(device)}
                    disabled={forgetDevice.isPending}
                  >
                    <TrashIcon size={14} />
                  </SmallButton>
                </DeviceActions>
              </DeviceRow>
            ))}
          </DeviceList>
        )}

        {/* Rename dialog */}
        <Dialog open={!!editTarget} onOpenChange={(open) => !open && setEditTarget(null)}>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>Rename device</DialogTitle>
              <DialogDescription>Give this device a recognizable name.</DialogDescription>
            </DialogHeader>
            <Input
              value={draft.values.name ?? ''}
              onChange={(e) => draft.updateField('name', e.target.value)}
              onKeyDown={(e) => e.key === 'Enter' && handleRename()}
              autoFocus
            />
            {draft.status === 'conflict' && <div role="alert">
              This device changed elsewhere.
              <Button onClick={() => draft.resolveConflict('server')}>Use server name</Button>
              <Button onClick={() => draft.resolveConflict('local')}>Keep my name</Button>
            </div>}
            {draft.status === 'unavailable' && <p role="alert">This device is no longer available. Your name is retained for recovery.</p>}
            <DialogFooter>
              <Button variant="outline" onClick={() => setEditTarget(null)}>Cancel</Button>
              <Button onClick={handleRename} disabled={renameDevice.isPending || !draft.canSave || !draft.values.name?.trim()}>
                {renameDevice.isPending ? <DialogSpinnerIcon size={14} /> : null}
                Rename
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>

        {/* Forget confirmation */}
        <Dialog open={!!forgetTarget} onOpenChange={(open) => !open && setForgetTarget(null)}>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>Forget device</DialogTitle>
              <DialogDescription>
                Remove &quot;<ContentText textRole="body" text={forgetTarget?.name || 'Unknown Device'} />&quot; from your account?
                Session history from this device will be preserved.
              </DialogDescription>
            </DialogHeader>
            <DialogFooter>
              <Button variant="outline" onClick={() => setForgetTarget(null)}>Cancel</Button>
              <Button variant="destructive" onClick={handleForget} disabled={forgetDevice.isPending || !devices.some(device => device.publicId === forgetTarget?.publicId)}>
                {forgetDevice.isPending ? <DialogSpinnerIcon size={14} /> : null}
                Forget
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      </Container>

      <CompanionPairing />

      <Container>
        <div>
          <HeaderText>Signed-in TVs and apps</HeaderText>
          <Subtext>
            TVs and apps signed in to your account
          </Subtext>
        </div>

        {isSignedInLoading ? (
          <LoadingWrapper>
            <SpinnerIcon size={16} />
          </LoadingWrapper>
        ) : signedInDevices.length === 0 ? (
          <EmptyState>
            <EmptyIcon size={24} />
            <EmptyText>No TVs or apps are signed in</EmptyText>
          </EmptyState>
        ) : (
          <DeviceList>
            {signedInDevices.map((device) => (
              <DeviceRow key={device.chainId}>
                <DeviceInfo>
                  <DeviceIcon size={14} />
                  <div style={{ minWidth: 0 }}>
                    <DeviceName textRole="body" text={device.deviceName} element="p" />
                    <DeviceMeta>
                      {device.clientName !== device.deviceName && `${device.clientName} · `}
                      {device.lastUsedAt ? `Last used ${formatRelative(device.lastUsedAt)}` : 'Not used yet'}
                    </DeviceMeta>
                  </div>
                </DeviceInfo>
                <DeviceActions>
                  <SmallButton
                    aria-label={`Revoke ${device.deviceName}`}
                    onClick={() => setRevokeTarget(device)}
                    disabled={revokeSignedInDevice.isPending}
                  >
                    <TrashIcon size={14} />
                  </SmallButton>
                </DeviceActions>
              </DeviceRow>
            ))}
          </DeviceList>
        )}

        {/* Revoke signed-in confirmation */}
        <Dialog open={!!revokeTarget} onOpenChange={(open) => !open && setRevokeTarget(null)}>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>Revoke sign-in</DialogTitle>
              <DialogDescription>
                Sign out &quot;<ContentText textRole="body" text={revokeTarget?.deviceName || 'Unknown Device'} />&quot;?
                It will have to sign in again to use your account.
              </DialogDescription>
            </DialogHeader>
            <DialogFooter>
              <Button variant="outline" onClick={() => setRevokeTarget(null)}>Cancel</Button>
              <Button
                variant="destructive"
                onClick={handleRevokeSignedInDevice}
                disabled={revokeSignedInDevice.isPending || !signedInDevices.some(device => device.chainId === revokeTarget?.chainId)}
              >
                {revokeSignedInDevice.isPending ? <DialogSpinnerIcon size={14} /> : null}
                Revoke
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      </Container>
    </Stack>
  )
}

function formatRelative(iso: string): string {
  const diffMs = Date.now() - new Date(iso).getTime()
  const diffDays = Math.floor(diffMs / (1000 * 60 * 60 * 24))
  if (diffDays < 1) return 'today'
  if (diffDays === 1) return 'yesterday'
  if (diffDays < 30) return `${diffDays}d ago`
  return new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })
}
