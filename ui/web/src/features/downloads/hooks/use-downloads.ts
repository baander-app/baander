import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import {
  deleteDownloadDelete,
  postActivityVideoProgress,
  postDownloadFetched,
  postDownloadRetry,
  useGetDownloadList,
  type DownloadResource,
} from '@/shared/api-client/gen/endpoints'
import { downloadAccount, getDownloadBridge, type DownloadAccount } from '../services/download-bridge'
import { startTransferForDownload } from '../services/download-transfer'

const QUEUE_REFRESH_MS = 30_000

export interface BridgeDownloadsState {
  folder: string
  downloads: BaanderDownloadEntry[]
  folderTotalBytes: number
  freeBytes: number | null
  loading: boolean
  error: string | null
}

const EMPTY_BRIDGE: BridgeDownloadsState = {
  folder: '',
  downloads: [],
  folderTotalBytes: 0,
  freeBytes: null,
  loading: false,
  error: null,
}

function sameAccount(left: DownloadAccount, right: DownloadAccount): boolean {
  return left.serverOrigin === right.serverOrigin && left.userId === right.userId
}

function errorStatus(error: unknown): number | null {
  const status = (error as { response?: { status?: unknown } })?.response?.status
  return typeof status === 'number' ? status : null
}

function errorMessage(error: unknown, fallback: string): string {
  const message = (error as { response?: { data?: { error?: { message?: unknown } } } })
    ?.response?.data?.error?.message
  return typeof message === 'string' && message !== '' ? message : fallback
}

/**
 * One account's downloads from the server, when that account is signed in, merged with this
 * desktop's manifest and bridge events. A signed-out account shows only its manifest.
 */
export function useDownloads(selectedAccount?: DownloadAccount) {
  const bridge = getDownloadBridge()
  const queryClient = useQueryClient()
  const userId = useAuthStore(state => state.user?.publicId ?? null)
  const authenticated = useAuthStore(state => state.isAuthenticated)
  const authAccount = useMemo(() => downloadAccount(userId), [userId])
  const account = selectedAccount ?? authAccount
  const online = authenticated && authAccount.serverOrigin === account.serverOrigin && authAccount.userId === account.userId
  const [bridgeState, setBridgeState] = useState<BridgeDownloadsState>(EMPTY_BRIDGE)
  const startedTransfers = useRef(new Set<string>())
  const confirmedFetches = useRef(new Set<string>())
  const [actionError, setActionError] = useState<string | null>(null)
  const [replayNotice, setReplayNotice] = useState<string | null>(null)

  const serverQuery = useGetDownloadList(undefined, {
    query: {
      enabled: Boolean(bridge) && online,
      staleTime: 0,
      retry: false,
    },
  })

  const refreshBridge = useCallback(async () => {
    if (!bridge) return
    try {
      const result = await Promise.resolve(bridge.list(account))
      setBridgeState(current => ({
        folder: result.folder,
        downloads: result.downloads,
        folderTotalBytes: result.folderTotalBytes,
        freeBytes: result.freeBytes,
        loading: false,
        error: current.error === null ? null : current.error,
      }))
    } catch {
      setBridgeState(current => ({
        ...current,
        loading: false,
        error: 'Could not read the downloads folder.',
      }))
    }
  }, [bridge, account])

  useEffect(() => {
    if (!bridge) return undefined
    let active = true
    Promise.resolve(bridge.list(account)).then(result => {
      if (!active) return
      setBridgeState({
        folder: result.folder,
        downloads: result.downloads,
        folderTotalBytes: result.folderTotalBytes,
        freeBytes: result.freeBytes,
        loading: false,
        error: null,
      })
    }).catch(() => {
      if (!active) return
      setBridgeState(current => ({
        ...current,
        loading: false,
        error: 'Could not read the downloads folder.',
      }))
    })
    const stop = bridge.onChanged(change => {
      if (!active || !sameAccount(change.account, account)) return
      setBridgeState(current => ({ ...current, downloads: change.downloads }))
      Promise.resolve(bridge.list(account)).then(result => {
        if (!active) return
        setBridgeState(current => ({
          ...current,
          folder: result.folder,
          downloads: result.downloads,
          folderTotalBytes: result.folderTotalBytes,
          freeBytes: result.freeBytes,
          loading: false,
        }))
      }).catch(() => undefined)
    })
    return () => {
      active = false
      stop()
    }
  }, [bridge, account])

  const serverRows = useMemo(() => serverQuery.data?.data ?? [], [serverQuery.data])
  const queued = serverRows.some(row => row.state === 'queued')
  const refetchServer = serverQuery.refetch

  useEffect(() => {
    if (!bridge || !queued) return undefined
    const timer = window.setInterval(() => {
      refetchServer().catch(() => undefined)
    }, QUEUE_REFRESH_MS)
    return () => window.clearInterval(timer)
  }, [bridge, queued, refetchServer])

  const refreshServer = useCallback(async () => {
    await queryClient.invalidateQueries({ queryKey: ['/api/downloads'] }).catch(() => undefined)
  }, [queryClient])

  useEffect(() => {
    if (!bridge || !online) return
    for (const row of serverRows) {
      if (row.state !== 'ready' || !row.transferUrl || !row.sha256 || !row.video) continue
      if (bridgeState.downloads.some(entry => entry.downloadId === row.id)) continue
      if (startedTransfers.current.has(row.id)) continue
      startedTransfers.current.add(row.id)
      Promise.resolve(startTransferForDownload(bridge, account, row)).catch(() => {
        startedTransfers.current.delete(row.id)
      })
    }
  }, [bridge, account, bridgeState.downloads, online, serverRows])

  useEffect(() => {
    if (!bridge) return
    for (const row of serverRows) {
      if (row.state !== 'ready' || !row.sha256) continue
      if (confirmedFetches.current.has(row.id)) continue
      const local = bridgeState.downloads.find(entry => entry.downloadId === row.id)
      if (!local || local.status !== 'ready') continue
      const sha256 = local.sha256 || row.sha256
      if (!/^[0-9a-fA-F]{64}$/.test(sha256)) continue
      confirmedFetches.current.add(row.id)
      Promise.resolve(postDownloadFetched(row.id, { sha256 })).then(() => refreshServer()).catch(error => {
        if (errorStatus(error) === 409 || errorStatus(error) === 410) return
        confirmedFetches.current.delete(row.id)
      })
    }
  }, [bridge, bridgeState.downloads, refreshServer, serverRows])

  useEffect(() => {
    if (!bridge || !online) return undefined
    let active = true
    let draining = false
    const drain = async () => {
      if (draining) return
      draining = true
      try {
        let reports: BaanderOfflineProgressReport[]
        try {
          reports = await bridge.drainProgress(account)
        } catch {
          return
        }
        for (const report of reports) {
          if (!active) return
          try {
            await postActivityVideoProgress(report.videoPublicId, {
              titleKind: report.titleKind,
              titleId: report.titleId,
              positionSeconds: report.positionSeconds,
              action: report.action,
              reportedAt: report.reportedAt,
            })
            await bridge.ackProgress(account, report.videoPublicId, report.reportedAt)
          } catch (error) {
            const status = errorStatus(error)
            if (status === 403 || status === 404) {
              await bridge.discardProgress(account, report.videoPublicId, report.reportedAt)
              if (active) {
                setReplayNotice('An offline viewing report was dropped because the video is no longer available on the server.')
              }
            } else {
              break
            }
          }
        }
      } finally {
        draining = false
      }
    }
    drain().catch(() => undefined)
    const onOnline = () => {
      drain().catch(() => undefined)
    }
    window.addEventListener('online', onOnline)
    return () => {
      active = false
      window.removeEventListener('online', onOnline)
    }
  }, [bridge, account, online])

  const pauseTransfer = useCallback(async (downloadId: string) => {
    if (!bridge) return
    try {
      await bridge.pauseTransfer(account, downloadId)
      await refreshBridge()
    } catch (error) {
      setActionError(errorMessage(error, 'Could not pause the transfer. Try again.'))
    }
  }, [bridge, account, refreshBridge])

  const resumeTransfer = useCallback(async (downloadId: string) => {
    if (!bridge) return
    try {
      await bridge.resumeTransfer(account, downloadId)
      await refreshBridge()
    } catch (error) {
      setActionError(errorMessage(error, 'Could not resume the transfer. Try again.'))
    }
  }, [bridge, account, refreshBridge])

  const removeLocal = useCallback(async (downloadId: string) => {
    if (!bridge) return false
    try {
      await bridge.deleteDownload(account, downloadId)
      await refreshBridge()
      return true
    } catch (error) {
      setActionError(errorMessage(error, 'Could not remove the local file. Try again.'))
      return false
    }
  }, [bridge, account, refreshBridge])

  const deleteDownload = useCallback(async (downloadId: string, row: DownloadResource | null) => {
    if (!bridge) return false
    try {
      const removed = await bridge.deleteDownload(account, downloadId)
      if (online && row && ['queued', 'preparing', 'paused', 'ready', 'fetched'].includes(row.state)) {
        await deleteDownloadDelete(downloadId)
      }
      await refreshBridge()
      await refreshServer()
      return removed
    } catch (error) {
      setActionError(errorMessage(error, 'Could not delete the download. Try again.'))
      return false
    }
  }, [bridge, account, online, refreshBridge, refreshServer])

  const retryServerDownload = useCallback(async (row: DownloadResource, title?: string) => {
    try {
      const response = await postDownloadRetry(row.id)
      const next = response.data
      if (bridge && (next.state === 'ready' || next.state === 'fetched')) {
        Promise.resolve(startTransferForDownload(bridge, account, next, title)).catch(() => undefined)
      }
      await refreshServer()
      if (bridge && (next.state === 'ready' || next.state === 'fetched')) {
        await refreshBridge()
      }
      return next
    } catch (error) {
      setActionError(errorMessage(error, 'Could not retry the download. Try again.'))
      return null
    }
  }, [bridge, account, refreshBridge, refreshServer])

  const retryTransfer = useCallback(async (row: DownloadResource, title?: string, local?: BaanderDownloadEntry) => {
    if (!bridge) return
    try {
      if (local && (row.state !== 'ready' && row.state !== 'fetched')) {
        await bridge.resumeTransfer(account, row.id)
      } else {
        await startTransferForDownload(bridge, account, row, title)
      }
      await refreshBridge()
    } catch (error) {
      setActionError(errorMessage(error, 'Could not retry the transfer. Try again.'))
    }
  }, [bridge, account, refreshBridge])

  const fetchAgain = useCallback(async (row: DownloadResource, title?: string) => {
    if (!bridge) return
    try {
      await startTransferForDownload(bridge, account, row, title)
      await refreshBridge()
    } catch (error) {
      setActionError(errorMessage(error, 'Could not fetch the file again. Try again.'))
    }
  }, [bridge, account, refreshBridge])

  const revealDownload = useCallback(async (downloadId: string) => {
    if (!bridge) return
    try {
      await bridge.revealDownload(account, downloadId)
    } catch (error) {
      setActionError(errorMessage(error, 'Could not open the downloads folder. Try again.'))
    }
  }, [bridge, account])

  const readTracks = useCallback(async (downloadId: string) => {
    if (!bridge) return null
    try {
      return await bridge.readTracks(account, downloadId)
    } catch (error) {
      setActionError(errorMessage(error, 'Could not read the offline file. Try again.'))
      return null
    }
  }, [bridge, account])

  const resetActionError = useCallback(() => setActionError(null), [])

  return {
    bridge,
    account,
    online,
    serverRows,
    serverQuery,
    bridgeState,
    actionError,
    replayNotice,
    resetActionError,
    refreshBridge,
    refreshServer,
    pauseTransfer,
    resumeTransfer,
    removeLocal,
    deleteDownload,
    retryServerDownload,
    retryTransfer,
    fetchAgain,
    revealDownload,
    readTracks,
  }
}
