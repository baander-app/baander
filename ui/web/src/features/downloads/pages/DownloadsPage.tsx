import { useMemo, useState, type ReactNode } from 'react'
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
import { useLiveOutageStore } from '@/shared/live/outage-store'
import { textRole } from '@/shared/theme'
import { formatBytes } from '@/shared/utils/format-human'
import { DownloadItemRow } from '../components/DownloadItemRow'
import { DownloadsFrame } from '../components/DownloadsFrame'
import { useDownloadAccounts } from '../hooks/use-download-accounts'
import { useDownloadDevice } from '../hooks/use-download-device'
import { useDownloads } from '../hooks/use-downloads'
import {
  downloadAccount,
  getDownloadBridge,
  sameAccount,
  type DownloadAccount,
  type DownloadBridge,
} from '../services/download-bridge'
import { describeRow, downloadRows, type DownloadRow } from '../services/download-rows'
import { canTransfer } from '../services/download-transfer'
import { useDownloadsRuntimeStore } from '../stores/downloads-runtime-store'

const Page = styled.main`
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
  align-content: start;
  justify-items: start;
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

const HeaderActions = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
`

const BackLink = styled(Link)`
  ${textRole('body-sm')}
  color: var(--color-accent-text);
`

export function DownloadsPage() {
  const bridge = getDownloadBridge()
  if (!bridge) {
    return (
      <Page>
        <PageHeader>
          <Empty>
            Downloads are in the Bånder desktop app, which keeps files on the computer it runs on. This
            browser has no downloads of its own.
          </Empty>
        </PageHeader>
      </Page>
    )
  }
  return (
    <DownloadsFrame>
      <DownloadsPageGate bridge={bridge} />
    </DownloadsFrame>
  )
}

/** The page's heading, and the way back to the library, which this page has no navigation for. */
function PageHeader({ children, action }: { children?: ReactNode; action?: ReactNode }) {
  const authenticated = useAuthStore(state => state.isAuthenticated)
  return (
    <Header>
      <HeaderRow>
        <Heading>Downloads</Heading>
        <HeaderActions>
          {action}
          {authenticated
            ? <BackLink to="/">Back to library</BackLink>
            : <BackLink to="/login">Sign in</BackLink>}
        </HeaderActions>
      </HeaderRow>
      {children}
    </Header>
  )
}

function DownloadsPageGate({ bridge }: { bridge: DownloadBridge }) {
  const userId = useAuthStore(state => (state.isAuthenticated ? state.user?.publicId ?? null : null))
  const member = useMemo(() => (userId === null ? null : downloadAccount(userId)), [userId])
  const { accounts, error, refresh } = useDownloadAccounts()
  const [selected, setSelected] = useState<DownloadAccount | null>(null)
  const [choosing, setChoosing] = useState(false)

  // The signed-in member's downloads on the server need no file or entry on this device.
  const stored = accounts ?? []
  const known = member && !stored.some(account => sameAccount(account, member)) ? [member, ...stored] : stored
  const active = selected ?? member ?? (known.length === 1 ? known[0] : null)

  if (active && !choosing) {
    return (
      <DownloadsPageContent
        key={`${active.serverOrigin}|${active.userId}`}
        bridge={bridge}
        account={active}
        onChooseAccount={known.length > 1 ? () => setChoosing(true) : undefined}
      />
    )
  }

  if (error !== null) {
    return (
      <Page>
        <PageHeader />
        <ErrorBanner message={error} onRetry={refresh} />
      </Page>
    )
  }

  if (accounts === null) {
    return (
      <Page>
        <PageHeader />
        <Skeleton style={{ height: '4rem' }} />
      </Page>
    )
  }

  if (known.length === 0) {
    return (
      <Page>
        <PageHeader>
          <Empty>No downloads are stored for an account on this device yet.</Empty>
        </PageHeader>
      </Page>
    )
  }

  return (
    <Page>
      <PageHeader>
        <AccountChooser aria-labelledby="downloads-account-heading">
          <h2 id="downloads-account-heading">Choose an account</h2>
          <Empty>Pick the account whose downloads you want to see on this device.</Empty>
          <AccountList>
            {known.map(account => (
              <li key={`${account.serverOrigin}|${account.userId}`}>
                <AccountButton
                  variant="outline"
                  onClick={() => {
                    setSelected(account)
                    setChoosing(false)
                  }}
                >
                  <AccountId>{account.userId}</AccountId>
                  <AccountOrigin>
                    {account.serverOrigin}
                    {member && sameAccount(account, member) ? ' · signed in' : ''}
                  </AccountOrigin>
                </AccountButton>
              </li>
            ))}
          </AccountList>
        </AccountChooser>
      </PageHeader>
    </Page>
  )
}

interface DownloadsPageContentProps {
  bridge: DownloadBridge
  account: DownloadAccount
  onChooseAccount?: () => void
}

function DownloadsPageContent({ bridge, account, onChooseAccount }: DownloadsPageContentProps) {
  const navigate = useNavigate()
  const { deviceId } = useDownloadDevice()
  const {
    online,
    serverRows,
    serverQuery,
    local,
    refreshLocal,
    actionError,
    pauseTransfer,
    fetchFile,
    deleteDownload,
    prepareAgain,
    revealDownload,
    chooseFolder,
  } = useDownloads(bridge, account)
  const replayNotice = useDownloadsRuntimeStore(state => state.replayNotice)
  const refusedStarts = useDownloadsRuntimeStore(state => state.refusedStarts)
  const unreachable = useLiveOutageStore(state => state.since !== null)
  const [deleteTarget, setDeleteTarget] = useState<DownloadRow | null>(null)
  const [deleting, setDeleting] = useState(false)
  const [dismissed, setDismissed] = useState<ReadonlySet<string>>(() => new Set())

  const rows = useMemo(
    () => downloadRows(serverRows, local.downloads, deviceId).filter(row => !dismissed.has(row.id)),
    [deviceId, dismissed, local.downloads, serverRows],
  )
  // Without a connection the server's list stays pending, and this device's own downloads are the whole answer.
  const loading = (!local.loaded && local.error === null) || (online && serverQuery.isPending && !unreachable)
  const incomplete = local.error !== null || (online && !serverQuery.isSuccess)

  function playRow(row: DownloadRow) {
    const params = new URLSearchParams({ server: account.serverOrigin, user: account.userId })
    navigate(`/downloads/play/${encodeURIComponent(row.id)}?${params.toString()}`)
  }

  /** The server goes on listing downloads that ended, so the page hides a removed one itself. */
  async function removeRow(row: DownloadRow) {
    const removed = await deleteDownload(row.id, row.server)
    if (removed) setDismissed(current => new Set(current).add(row.id))
  }

  async function confirmDelete() {
    if (!deleteTarget || deleting) return
    setDeleting(true)
    await removeRow(deleteTarget)
    setDeleteTarget(null)
    setDeleting(false)
  }

  function rowActions(row: DownloadRow) {
    const { server, local: entry, view } = row
    const deleteButton = (
      <Button size="sm" variant="ghost" onClick={() => setDeleteTarget(row)}>Delete</Button>
    )
    const removeButton = (
      <Button size="sm" variant="ghost" onClick={() => removeRow(row)}>Remove</Button>
    )
    const fetchButton = (label: string) => (
      <Button size="sm" variant="outline" onClick={() => fetchFile(server, entry)}>{label}</Button>
    )
    switch (view) {
      case 'queued':
      case 'preparing':
      case 'paused':
      case 'elsewhere':
        return deleteButton
      case 'to_fetch':
        return (
          <>
            {server?.device === deviceId ? fetchButton(server?.state === 'fetched' ? 'Fetch again' : 'Fetch file') : null}
            {deleteButton}
          </>
        )
      case 'transferring':
        return (
          <>
            <Button size="sm" variant="outline" onClick={() => pauseTransfer(row.id)}>Pause transfer</Button>
            {deleteButton}
          </>
        )
      case 'transfer_paused':
        return <>{fetchButton('Resume transfer')}{deleteButton}</>
      case 'transfer_failed':
        return <>{fetchButton('Retry transfer')}{removeButton}</>
      case 'missing':
        return <>{server && canTransfer(server) ? fetchButton('Fetch again') : null}{removeButton}</>
      case 'verified':
        return (
          <>
            <Button size="sm" variant="outline" onClick={() => playRow(row)}>Play</Button>
            <Button size="sm" variant="ghost" onClick={() => revealDownload(row.id)}>Reveal in folder</Button>
            {deleteButton}
          </>
        )
      case 'failed':
        return (
          <>
            <Button size="sm" variant="outline" onClick={() => server && prepareAgain(server)}>Retry</Button>
            {removeButton}
          </>
        )
      case 'ended':
        return removeButton
    }
  }

  return (
    <Page>
      <PageHeader
        action={onChooseAccount
          ? <Button size="sm" variant="ghost" onClick={onChooseAccount}>Choose another account</Button>
          : null}
      >
        {onChooseAccount ? <Empty>Account: {account.userId} · {account.serverOrigin}</Empty> : null}
      </PageHeader>

      {actionError ? <ErrorBanner message={actionError} /> : null}
      {online && replayNotice ? <p role="status">{replayNotice}</p> : null}
      {online && serverQuery.isError ? (
        <ErrorBanner
          message="Could not load your downloads. Try again."
          onRetry={() => serverQuery.refetch().catch(() => undefined)}
        />
      ) : null}
      {local.error ? <ErrorBanner message={local.error} onRetry={refreshLocal} /> : null}

      {local.loaded ? (
        <Summary aria-label="Download storage">
          <SummaryItem>
            <SummaryLabel>Folder</SummaryLabel>
            <SummaryValue>{local.folder || '—'}</SummaryValue>
            <Button size="xs" variant="outline" onClick={chooseFolder}>Change folder</Button>
          </SummaryItem>
          <SummaryItem>
            <SummaryLabel>Total size</SummaryLabel>
            <SummaryValue>{formatBytes(local.folderTotalBytes)}</SummaryValue>
          </SummaryItem>
          <SummaryItem>
            <SummaryLabel>Free space</SummaryLabel>
            <SummaryValue>{local.freeBytes === null ? 'Unknown' : formatBytes(local.freeBytes)}</SummaryValue>
          </SummaryItem>
        </Summary>
      ) : null}

      {rows.length > 0 ? (
        <List aria-label="Downloads">
          {rows.map(row => {
            const { status, detail, percent } = describeRow(row, refusedStarts.includes(row.id))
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
      ) : null}
      {loading ? <Skeleton role="status" aria-label="Loading downloads" style={{ height: '4rem' }} /> : null}
      {rows.length === 0 && !loading && !incomplete ? <Empty>No downloads yet.</Empty> : null}
      {online && unreachable && serverQuery.isPending ? (
        <Empty>The server cannot be reached. Only the downloads on this device are listed.</Empty>
      ) : null}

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
