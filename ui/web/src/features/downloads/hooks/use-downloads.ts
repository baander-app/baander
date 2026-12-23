import { useMemo, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { apiErrorReason, parseApiError } from '@/features/auth/lib/parse-api-error'
import {
  deleteDownloadDelete,
  postDownloadRetry,
  useGetDownloadList,
  type DownloadResource,
} from '@/shared/api-client/gen/endpoints'
import { downloadAccount, sameAccount, type DownloadAccount, type DownloadBridge } from '../services/download-bridge'
import { serverReasonText } from '../services/download-presentation'
import { canTransfer, startTransferForDownload } from '../services/download-transfer'
import { errorStatus } from '../services/server-answer'
import { useDownloadsRuntimeStore } from '../stores/downloads-runtime-store'
import { useLocalDownloads } from './use-local-downloads'

/** The states in which the server prepares or keeps a file, which a delete ends. */
const HELD_BY_SERVER: readonly DownloadResource['state'][] = ['queued', 'preparing', 'paused', 'ready', 'fetched']

/**
 * What the downloads page lists and does for one account: this desktop's manifest, and the member's
 * downloads on the server when the account is the signed-in one.
 */
export function useDownloads(bridge: DownloadBridge, account: DownloadAccount) {
  const client = useQueryClient()
  const userId = useAuthStore(state => (state.isAuthenticated ? state.user?.publicId ?? null : null))
  const online = userId !== null && sameAccount(downloadAccount(userId), account)
  const { local, refresh: refreshLocal } = useLocalDownloads(account)
  const [actionError, setActionError] = useState<string | null>(null)
  const serverQuery = useGetDownloadList(undefined, { query: { enabled: online, staleTime: 0, retry: false } })
  const serverRows = useMemo(() => (online ? serverQuery.data?.data ?? [] : []), [online, serverQuery.data])

  /** Runs an action and answers whether it succeeded; the page shows what went wrong. */
  const act = async (action: () => Promise<unknown>, failure: string): Promise<boolean> => {
    setActionError(null)
    try {
      await action()
      return true
    } catch (error) {
      const reason = apiErrorReason(error)
      setActionError(reason === null ? parseApiError(error, failure).message : serverReasonText(reason))
      return false
    } finally {
      refreshLocal()
    }
  }

  const refreshServer = () => {
    client.invalidateQueries({ queryKey: ['/api/downloads'] }).catch(() => undefined)
  }

  const pauseTransfer = (downloadId: string) => act(
    () => bridge.pauseTransfer(account, downloadId),
    'Could not pause the transfer. Try again.',
  )

  /** Fetches the file, or continues an unfinished one: with the server's present address when there is one. */
  const fetchFile = (row: DownloadResource | null, entry: BaanderDownloadEntry | null) => act(async () => {
    if (row && canTransfer(row)) {
      await startTransferForDownload(bridge, account, row, entry)
      useDownloadsRuntimeStore.getState().clearRefusedStart(row.id)
    } else if (entry) {
      await bridge.resumeTransfer(account, entry.downloadId)
    }
  }, 'Could not fetch the file. Try again.')

  /** Releases the server's copy first, so that a failure leaves the download whole and in the list. */
  const deleteDownload = (downloadId: string, row: DownloadResource | null) => act(async () => {
    if (row && HELD_BY_SERVER.includes(row.state)) {
      await deleteDownloadDelete(downloadId).catch((error: unknown) => {
        if (errorStatus(error) !== 404) throw error
      })
      refreshServer()
    }
    await bridge.deleteDownload(account, downloadId)
  }, 'Could not delete the download. Try again.')

  const prepareAgain = (row: DownloadResource) => act(async () => {
    await postDownloadRetry(row.id)
    refreshServer()
  }, 'Could not retry the download. Try again.')

  const revealDownload = (downloadId: string) => act(
    () => bridge.revealDownload(account, downloadId),
    'Could not open the downloads folder. Try again.',
  )

  const chooseFolder = () => act(
    () => bridge.chooseFolder(),
    'Could not change the downloads folder. Try again.',
  )

  return {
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
  }
}
