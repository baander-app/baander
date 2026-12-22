import { useMemo, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import styled from 'styled-components'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { Button } from '@/shared/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { ErrorBanner } from '@/shared/components/error-banner'
import { textRole } from '@/shared/theme'
import { formatBytes } from '@/shared/utils/format-human'
import {
  DownloadResourceState,
  type DownloadResource,
} from '@/shared/api-client/gen/endpoints'
import { useDownloadAccounts } from '../hooks/use-download-accounts'
import { useDownloads } from '../hooks/use-downloads'
import { DownloadItemRow } from '../components/DownloadItemRow'
import {
  downloadAccount,
  getDownloadBridge,
  type DownloadAccount,
} from '../services/download-bridge'
import {
  pauseReasonText,
  serverReasonText,
  stageLabel,
  transferFailureText,
} from '../services/download-presentation'

const Page = styled.div`
  display: grid;
  gap: var(--space-lg);
  padding: var(--space-lg);
  align-content: start;
`

const Header = styled.header`
  display: grid;
  gap: var(--space-sm);
`

const Heading = styled.h1`
  ${textRole('title-lg')}
`

const Summary = styled.section`
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-lg);
  padding: var(--space-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
`

const SummaryItem = styled.div`
  display: grid;
  gap: 0.125rem;
  min-width: 8rem;
`

const SummaryLabel = styled.p`
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const SummaryValue = styled.p`
  ${textRole('body')}
  overflow-wrap: anywhere;
`

const List = styled.ul`
  display: grid;
  gap: var(--space-sm);
  margin: 0;
  padding: 0;
  list-style: none;
`

const Empty = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const AccountChooser = styled.section`
  display: grid;
  gap: var(--space-sm);
  max-width: 36rem;
`

const AccountList = styled.ul`
  display: grid;
  gap: var(--space-sm);
  margin: 0;
  padding: 0;
  list-style: none;
`

const AccountButton = styled(Button)`
  display: grid;
  justify-items: start;
  width: 100%;
  height: auto;
  padding: var(--space-md);
  text-align: left;
`

const AccountId = styled.span`
  ${textRole('body')}
`

const AccountOrigin = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
  overflow-wrap: anywhere;
`

const HeaderRow = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-sm);
`

const BackLink = styled(Link)`
  ${textRole('body-sm')}
  color: var(--color-accent-text);
`

type RowView =
  | 'queued'
  | 'preparing'
  | 'paused'
  | 'transferring'
  | 'transfer_paused'
  | 'verified'
  | 'ready_to_fetch'
  | 'missing'
  | 'mismatch'
  | 'failed'
  | 'failed_local'
  | 'ended'

interface RowModel {
  id: string
  title: string
  server: DownloadResource | null
  local: BaanderDownloadEntry | null
  view: RowView
}

function viewFor(server: DownloadResource | null, local: BaanderDownloadEntry | null): RowView {
  if (local?.status === 'failed' && local.failure === 'checksum_mismatch') return 'mismatch'
  if (server) {
    switch (server.state) {
      case 'queued':
        return 'queued'
      case 'preparing':
        return 'preparing'
      case 'paused':
        return 'paused'
      case 'ready':
        if (local?.status === 'transferring') return 'transferring'
        if (local?.status === 'paused') return 'transfer_paused'
        if (local?.status === 'missing') return 'missing'
        if (local?.status === 'failed') return 'failed_local'
        if (local?.status === 'ready') return 'verified'
        return 'ready_to_fetch'
      case 'fetched':
        if (local?.status === 'missing') return 'missing'
        if (local?.status === 'failed') return 'failed_local'
        if (local?.status === 'transferring') return 'transferring'
        if (local?.status === 'paused') return 'transfer_paused'
        return 'verified'
      case 'failed':
        return 'failed'
      case 'cancelled':
      case 'released':
      case 'expired':
        if (local?.status === 'ready') return 'verified'
        if (local?.status === 'missing') return 'missing'
        return 'ended'
      default:
        break
    }
  }
  if (local) {
    if (local.status === 'ready') return 'verified'
    if (local.status === 'transferring') return 'transferring'
    if (local.status === 'paused') return 'transfer_paused'
    if (local.status === 'missing') return 'missing'
    if (local.status === 'failed') return 'failed_local'
  }
  return 'ended'
}

function stateLabel(state: DownloadResourceState): string {
  switch (state) {
    case 'queued':
      return 'Queued'
    case 'preparing':
      return 'Preparing'
    case 'paused':
      return 'Paused'
    case 'ready':
      return 'Ready'
    case 'fetched':
      return 'Downloaded'
    case 'failed':
      return 'Failed'
    case 'cancelled':
      return 'Cancelled'
    case 'released':
      return 'Released'
    case 'expired':
      return 'Expired'
  }
}

function transferPercent(local: BaanderDownloadEntry): number | null {
  if (local.sizeBytes <= 0) return null
  return Math.max(0, Math.min(100, Math.round((local.receivedBytes / local.sizeBytes) * 100)))
}

function sameAccount(left: DownloadAccount, right: DownloadAccount): boolean {
  return left.serverOrigin === right.serverOrigin && left.userId === right.userId
}

export function DownloadsPage() {
  if (!getDownloadBridge()) return null
  return <DownloadsPageGate />
}

function DownloadsPageGate() {
  const bridge = getDownloadBridge()
  const userId = useAuthStore(state => state.user?.publicId ?? null)
  const authenticated = useAuthStore(state => state.isAuthenticated)
  const authAccount = useMemo(() => downloadAccount(userId), [userId])
  const { accounts, error, refresh } = useDownloadAccounts()
  const [selected, setSelected] = useState<DownloadAccount | null>(null)

  if (!bridge) return null

  if (accounts === null && error === null) {
    return (
      <Page>
        <Header><Heading>Downloads</Heading></Header>
        <Skeleton style={{ height: '4rem' }} />
      </Page>
    )
  }

  if (error !== null) {
    return (
      <Page>
        <Header><Heading>Downloads</Heading></Header>
        <ErrorBanner message={error} onRetry={() => { refresh().catch(() => undefined) }} />
      </Page>
    )
  }

  const known = accounts ?? []
  const chosen = selected !== null && known.some(account => sameAccount(account, selected))
    ? selected
    : null
  const singleAccount = known.length === 1 ? known.at(0) ?? null : null
  const activeAccount = chosen
    ?? singleAccount
    ?? (known.length === 0 && authenticated && userId ? authAccount : null)

  if (known.length > 1 && activeAccount === null) {
    return (
      <Page>
        <Header>
          <Heading>Downloads</Heading>
          <AccountChooser aria-labelledby="downloads-account-heading">
            <h2 id="downloads-account-heading">Choose an account</h2>
            <Empty>Pick the account whose downloads you want to see on this device.</Empty>
            <AccountList>
              {known.map(account => (
                <li key={`${account.serverOrigin}|${account.userId}`}>
                  <AccountButton
                    variant="outline"
                    onClick={() => setSelected(account)}
                  >
                    <AccountId>{account.userId}</AccountId>
                    <AccountOrigin>{account.serverOrigin}</AccountOrigin>
                  </AccountButton>
                </li>
              ))}
            </AccountList>
          </AccountChooser>
        </Header>
      </Page>
    )
  }

  if (activeAccount === null) {
    return (
      <Page>
        <Header>
          <Heading>Downloads</Heading>
          <Empty>No downloads are stored for an account on this device yet.</Empty>
          {!authenticated ? <BackLink to="/login">Sign in</BackLink> : null}
        </Header>
      </Page>
    )
  }

  return (
    <DownloadsPageContent
      account={activeAccount}
      accountCount={known.length}
      onChooseAccount={known.length > 1 ? () => setSelected(null) : undefined}
    />
  )
}

function DownloadsPageContent({
  account,
  accountCount,
  onChooseAccount,
}: {
  account: DownloadAccount
  accountCount: number
  onChooseAccount?: () => void
}) {
  const bridge = getDownloadBridge()
  const navigate = useNavigate()
  const downloads = useDownloads(account)
  const {
    online,
    serverRows,
    serverQuery,
    bridgeState,
    actionError,
    replayNotice,
    resetActionError,
    pauseTransfer,
    resumeTransfer,
    removeLocal,
    deleteDownload,
    retryServerDownload,
    retryTransfer,
    fetchAgain,
    revealDownload,
  } = downloads
  const [deleteTarget, setDeleteTarget] = useState<RowModel | null>(null)
  const [deleting, setDeleting] = useState(false)
  const [dismissed, setDismissed] = useState<Set<string>>(() => new Set())

  const rows = useMemo<RowModel[]>(() => {
    const serverById = new Map(serverRows.map(row => [row.id, row]))
    const localById = new Map(bridgeState.downloads.map(entry => [entry.downloadId, entry]))
    const ids = [
      ...serverRows.map(row => row.id),
      ...bridgeState.downloads.map(entry => entry.downloadId).filter(id => !serverById.has(id)),
    ]
    const uniqueIds = [...new Set(ids)]
    return uniqueIds.map(id => {
      const server = serverById.get(id) ?? null
      const local = localById.get(id) ?? null
      const view = viewFor(server, local)
      const title = local?.title
        ?? (server?.video ? `Video ${server.video}` : null)
        ?? (server ? `Download ${server.id}` : id)
      return { id, title, server, local, view }
    }).filter(row => !dismissed.has(row.id))
  }, [bridgeState.downloads, dismissed, serverRows])

  if (!bridge) return null

  function playRow(row: RowModel) {
    if (row.local?.status !== 'ready') return
    const params = new URLSearchParams({
      server: account.serverOrigin,
      user: account.userId,
    })
    navigate(`/downloads/play/${encodeURIComponent(row.id)}?${params.toString()}`)
  }

  async function confirmDelete() {
    if (!deleteTarget || deleting) return
    setDeleting(true)
    try {
      await deleteDownload(deleteTarget.id, deleteTarget.server)
      setDeleteTarget(null)
    } finally {
      setDeleting(false)
    }
  }

  async function removeRow(row: RowModel) {
    await removeLocal(row.id)
    if (!row.server || ['cancelled', 'released', 'expired', 'failed'].includes(row.server.state)) {
      setDismissed(current => new Set(current).add(row.id))
    }
  }

  function rowStatus(row: RowModel): { status: string; detail: string | null; percent: number | null } {
    const server = row.server
    const local = row.local
    switch (row.view) {
      case 'queued':
        return {
          status: 'Queued',
          detail: [
            serverReasonText(server?.reason ?? 'slot'),
            server?.queuePosition != null ? `Position ${server.queuePosition}` : null,
          ].filter(Boolean).join(' · '),
          percent: null,
        }
      case 'preparing':
        return {
          status: 'Preparing',
          detail: `${stageLabel(server?.stage)} · ${server?.progressPercent ?? 0}%`,
          percent: server?.progressPercent ?? null,
        }
      case 'paused':
        return {
          status: 'Paused',
          detail: serverReasonText(server?.reason ?? 'live_playback'),
          percent: null,
        }
      case 'transferring':
        return {
          status: 'Transferring',
          detail: local
            ? `${formatBytes(local.receivedBytes)} of ${formatBytes(local.sizeBytes)}`
            : null,
          percent: local ? transferPercent(local) : null,
        }
      case 'transfer_paused':
        return {
          status: 'Paused',
          detail: pauseReasonText(local?.pauseReason ?? 'user'),
          percent: null,
        }
      case 'verified':
        return {
          status: server?.state === 'fetched' ? 'Downloaded' : 'Ready',
          detail: formatBytes(local?.sizeBytes ?? server?.fileBytes ?? 0),
          percent: null,
        }
      case 'ready_to_fetch':
        return {
          status: 'Ready',
          detail: server?.fileBytes != null ? formatBytes(server.fileBytes) : null,
          percent: null,
        }
      case 'missing':
        return {
          status: 'Missing',
          detail: 'The local file is missing.',
          percent: null,
        }
      case 'mismatch':
        return {
          status: 'Checksum mismatch',
          detail: 'The downloaded file does not match the server checksum.',
          percent: null,
        }
      case 'failed':
        return {
          status: 'Failed',
          detail: serverReasonText(server?.reason),
          percent: null,
        }
      case 'failed_local':
        return {
          status: 'Failed',
          detail: transferFailureText(local?.failure ?? null),
          percent: null,
        }
      case 'ended':
        return {
          status: server ? stateLabel(server.state) : 'Removed',
          detail: serverReasonText(server?.reason),
          percent: null,
        }
    }
  }

  function rowActions(row: RowModel) {
    const { server, local, view } = row
    const activeServer = server !== null && ['queued', 'preparing', 'paused', 'ready', 'fetched'].includes(server.state)
    const deleteButton = (
      <Button
        size="sm"
        variant="ghost"
        onClick={() => {
          resetActionError()
          setDeleteTarget(row)
        }}
      >
        Delete
      </Button>
    )
    const removeButton = (
      <Button size="sm" variant="ghost" onClick={() => { resetActionError(); removeRow(row).catch(() => undefined) }}>
        Remove
      </Button>
    )
    switch (view) {
      case 'queued':
      case 'preparing':
      case 'paused':
        return deleteButton
      case 'transferring':
        return (
          <>
            <Button size="sm" variant="outline" onClick={() => { pauseTransfer(row.id).catch(() => undefined) }}>
              Pause transfer
            </Button>
            {deleteButton}
          </>
        )
      case 'transfer_paused':
        return (
          <>
            <Button size="sm" variant="outline" onClick={() => { resumeTransfer(row.id).catch(() => undefined) }}>
              Resume transfer
            </Button>
            {deleteButton}
          </>
        )
      case 'verified':
        return (
          <>
            <Button size="sm" variant="outline" onClick={() => playRow(row)}>
              Play
            </Button>
            <Button size="sm" variant="ghost" onClick={() => { revealDownload(row.id).catch(() => undefined) }}>
              Reveal in folder
            </Button>
            {activeServer || local ? deleteButton : removeButton}
          </>
        )
      case 'ready_to_fetch':
        return (
          <>
            <Button
              size="sm"
              variant="outline"
              onClick={() => {
                if (server) fetchAgain(server, row.title).catch(() => undefined)
              }}
            >
              Fetch again
            </Button>
            {deleteButton}
          </>
        )
      case 'missing':
        return (
          <>
            {server && (server.state === 'ready' || server.state === 'fetched') ? (
              <Button
                size="sm"
                variant="outline"
                onClick={() => { fetchAgain(server, row.title).catch(() => undefined) }}
              >
                Fetch again
              </Button>
            ) : null}
            {removeButton}
          </>
        )
      case 'mismatch':
        return (
          <>
            <Button
              size="sm"
              variant="outline"
              onClick={() => {
                if (server) retryTransfer(server, row.title, local ?? undefined).catch(() => undefined)
                else if (local) resumeTransfer(row.id).catch(() => undefined)
              }}
            >
              Retry transfer
            </Button>
            {removeButton}
          </>
        )
      case 'failed':
        return (
          <>
            <Button
              size="sm"
              variant="outline"
              onClick={() => {
                if (server) retryServerDownload(server, row.title).catch(() => undefined)
              }}
            >
              Retry
            </Button>
            {removeButton}
          </>
        )
      case 'failed_local':
        return (
          <>
            <Button
              size="sm"
              variant="outline"
              onClick={() => {
                if (server) retryTransfer(server, row.title, local ?? undefined).catch(() => undefined)
                else if (local) resumeTransfer(row.id).catch(() => undefined)
              }}
            >
              Retry transfer
            </Button>
            {removeButton}
          </>
        )
      case 'ended':
        return removeButton
      default:
        return null
    }
  }

  return (
    <Page>
      <Header>
        <HeaderRow>
          <Heading>Downloads</Heading>
          <div>
            {accountCount > 1 && onChooseAccount ? (
              <Button size="sm" variant="ghost" onClick={onChooseAccount}>Choose another account</Button>
            ) : null}
            {!online ? <BackLink to="/login">Sign in to sync</BackLink> : null}
          </div>
        </HeaderRow>
        {accountCount > 1 ? <Empty>Account: {account.userId} · {account.serverOrigin}</Empty> : null}
      </Header>

      {actionError ? <ErrorBanner message={actionError} /> : null}
      {replayNotice ? <p role="status">{replayNotice}</p> : null}
      {online && serverQuery.isError ? (
        <ErrorBanner
          message="Could not load your downloads. Try again."
          onRetry={() => serverQuery.refetch().catch(() => undefined)}
        />
      ) : null}

      {bridgeState.loading && !bridgeState.folder ? (
        <Skeleton style={{ height: '4rem' }} />
      ) : (
        <Summary aria-label="Download storage">
          <SummaryItem>
            <SummaryLabel>Folder</SummaryLabel>
            <SummaryValue>{bridgeState.folder || '—'}</SummaryValue>
          </SummaryItem>
          <SummaryItem>
            <SummaryLabel>Total size</SummaryLabel>
            <SummaryValue>{formatBytes(bridgeState.folderTotalBytes)}</SummaryValue>
          </SummaryItem>
          <SummaryItem>
            <SummaryLabel>Free space</SummaryLabel>
            <SummaryValue>
              {bridgeState.freeBytes === null ? 'Unknown' : formatBytes(bridgeState.freeBytes)}
            </SummaryValue>
          </SummaryItem>
        </Summary>
      )}

      {bridgeState.error ? <ErrorBanner message={bridgeState.error} /> : null}

      {rows.length === 0 ? (
        <Empty>No downloads yet.</Empty>
      ) : (
        <List aria-label="Downloads">
          {rows.map(row => {
            const { status, detail, percent } = rowStatus(row)
            return (
              <DownloadItemRow
                key={row.id}
                title={row.title}
                status={status}
                detail={detail}
                percent={percent}
                actions={rowActions(row)}
              />
            )
          })}
        </List>
      )}

      <Dialog
        open={deleteTarget !== null}
        onOpenChange={open => {
          if (!open) setDeleteTarget(null)
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Delete download</DialogTitle>
            <DialogDescription>
              Delete {deleteTarget?.title ?? 'this download'}? This removes the local file and frees the server’s copy.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDeleteTarget(null)}>Cancel</Button>
            <Button variant="destructive" disabled={deleting} onClick={() => { confirmDelete().catch(() => undefined) }}>
              Delete
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

    </Page>
  )
}
