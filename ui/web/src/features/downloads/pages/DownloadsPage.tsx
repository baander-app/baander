import { useMemo, useState } from 'react'
import styled from 'styled-components'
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
import { useDownloads } from '../hooks/use-downloads'
import { DownloadItemRow } from '../components/DownloadItemRow'
import { getDownloadBridge } from '../services/download-bridge'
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

export function DownloadsPage() {
  if (!getDownloadBridge()) return null
  return <DownloadsPageContent />
}

function DownloadsPageContent() {
  const bridge = getDownloadBridge()
  const downloads = useDownloads()
  const {
    serverRows,
    serverQuery,
    bridgeState,
    actionError,
    resetActionError,
    pauseTransfer,
    resumeTransfer,
    removeLocal,
    deleteDownload,
    retryServerDownload,
    retryTransfer,
    fetchAgain,
    revealDownload,
    readTracks,
  } = downloads
  const [deleteTarget, setDeleteTarget] = useState<RowModel | null>(null)
  const [deleting, setDeleting] = useState(false)
  const [playing, setPlaying] = useState<{ title: string; media: BaanderDownloadMedia } | null>(null)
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

  async function playRow(row: RowModel) {
    const media = await readTracks(row.id)
    if (media) setPlaying({ title: row.title, media })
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
            <Button size="sm" variant="outline" onClick={() => { playRow(row).catch(() => undefined) }}>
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
        <Heading>Downloads</Heading>
      </Header>

      {actionError ? <ErrorBanner message={actionError} /> : null}
      {serverQuery.isError ? (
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

      <Dialog
        open={playing !== null}
        onOpenChange={open => {
          if (!open) setPlaying(null)
        }}
      >
        <DialogContent size="wide">
          <DialogHeader>
            <DialogTitle>Play {playing?.title ?? 'download'}</DialogTitle>
            <DialogDescription>{playing?.media.url}</DialogDescription>
          </DialogHeader>
          {playing ? (
            <video controls src={playing.media.url} style={{ width: '100%' }} />
          ) : null}
          <DialogFooter>
            <Button variant="outline" onClick={() => setPlaying(null)}>Close</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </Page>
  )
}
