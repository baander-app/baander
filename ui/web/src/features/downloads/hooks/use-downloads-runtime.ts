import { useCallback, useEffect, useMemo, useRef } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import {
  postActivityVideoProgress,
  postDownloadFetched,
  useGetDownloadList,
  type DownloadResource,
  type GetDownloadList200,
} from '@/shared/api-client/gen/endpoints'
import { useLiveOutageStore } from '@/shared/live/outage-store'
import { downloadAccount, sameAccount, type DownloadAccount, type DownloadBridge } from '../services/download-bridge'
import { canTransfer, startTransferForDownload, transferAddress } from '../services/download-transfer'
import { retryLoop, type RetryLoop } from '../services/retry-loop'
import { errorStatus, isRefusal } from '../services/server-answer'
import { useDownloadsRuntimeStore } from '../stores/downloads-runtime-store'
import { useDownloadDevice } from './use-download-device'
import { useLocalDownloads } from './use-local-downloads'

/** Other members' downloads move a queue, which no live update tells this member. */
const QUEUE_REFRESH_MS = 30_000
const SHA256 = /^[0-9a-f]{64}$/i

/**
 * Whether the app fetches the row's file by itself. It leaves a transfer that the member paused, one
 * that lacks space, and a file that went missing or did not verify.
 */
function shouldTransfer(account: DownloadAccount, row: DownloadResource, entry: BaanderDownloadEntry | undefined): boolean {
  if (!canTransfer(row)) return false
  if (!entry) return row.state === 'ready'
  if (entry.status === 'paused') return entry.pauseReason === 'interrupted'
  if (entry.status !== 'failed') return false
  // The server refuses an address whose session ended, and the next session's row has another one.
  return entry.failure === 'network_error'
    || (entry.failure === 'http_error' && transferAddress(account, row) !== entry.url)
}

async function replayReports(bridge: DownloadBridge, account: DownloadAccount, isCurrent: () => boolean): Promise<boolean> {
  let done = true
  for (const report of await bridge.drainProgress(account)) {
    if (!isCurrent()) return true
    const { videoPublicId, titleKind, titleId, positionSeconds, action, reportedAt } = report
    try {
      await postActivityVideoProgress(videoPublicId, { titleKind, titleId, positionSeconds, action, reportedAt })
      await bridge.ackProgress(account, videoPublicId, reportedAt)
    } catch (error) {
      if (isRefusal(error)) {
        await bridge.discardProgress(account, videoPublicId, reportedAt)
        if (isCurrent()) {
          useDownloadsRuntimeStore.getState().noteDroppedReport([403, 404, 410].includes(errorStatus(error) ?? 0)
            ? 'An offline viewing report was dropped because the video is no longer available on the server.'
            : 'An offline viewing report was dropped because the server refused it.')
        }
      } else if (errorStatus(error) === null) {
        return false
      } else {
        done = false
      }
    }
  }
  return done
}

/**
 * The download work of the signed-in member that goes on whichever page is open: it fetches the
 * files this device waits for, confirms them, and reports what was watched offline. Mount it once,
 * for one member's session.
 */
export function useDownloadsRuntime(bridge: DownloadBridge, userId: string): void {
  const client = useQueryClient()
  const account = useMemo(() => downloadAccount(userId), [userId])
  const { deviceId } = useDownloadDevice()
  const { local } = useLocalDownloads(account)
  const list = useGetDownloadList(deviceId === null ? undefined : { device: deviceId, list: 'kept' }, {
    query: { enabled: deviceId !== null, staleTime: 0, retry: false },
  })
  const rows = useMemo(() => (deviceId === null ? [] : list.data?.data ?? []), [deviceId, list.data])

  const refreshLists = useCallback(() => {
    client.invalidateQueries({ queryKey: ['/api/downloads'] }).catch(() => undefined)
  }, [client])

  useEffect(() => useDownloadsRuntimeStore.getState().reset, [])

  useEffect(() => {
    const timer = window.setInterval(() => {
      const lists = client.getQueriesData<GetDownloadList200>({ queryKey: ['/api/downloads'], type: 'active' })
      if (lists.some(([, answer]) => answer?.data.some(row => row.state === 'queued'))) refreshLists()
    }, QUEUE_REFRESH_MS)
    return () => window.clearInterval(timer)
  }, [client, refreshLists])

  /** Each state of a download that was acted on, so that a list read before the transfer began starts no second one. */
  const attempts = useRef(new Set<string>())
  useEffect(() => {
    if (!local.loaded) return
    const { noteRefusedStart, clearRefusedStart } = useDownloadsRuntimeStore.getState()
    for (const row of rows) {
      const entry = local.downloads.find(item => item.downloadId === row.id)
      // A file that was here and is gone was deleted.
      if (entry) attempts.current.add(row.id)
      const attempt = entry ? `${row.id}|${entry.updatedAt}` : row.id
      if (!shouldTransfer(account, row, entry) || attempts.current.has(attempt)) continue
      attempts.current.add(attempt)
      startTransferForDownload(bridge, account, row, entry).then(
        () => clearRefusedStart(row.id),
        () => {
          attempts.current.delete(attempt)
          noteRefusedStart(row.id)
        },
      )
    }
  }, [account, bridge, local.downloads, local.loaded, rows])

  /** The finished files that the server does not know this device to have, as `id|sha256`. */
  const unconfirmed = useMemo(() => rows
    .filter(row => row.state === 'ready')
    .flatMap(row => local.downloads.filter(entry =>
      entry.downloadId === row.id && entry.status === 'ready' && SHA256.test(entry.sha256)))
    .map(entry => `${entry.downloadId}|${entry.sha256}`)
    .join(' '), [local.downloads, rows])
  const waiting = useRef<string[]>([])
  const answered = useRef(new Set<string>())
  const confirmations = useRef<RetryLoop | null>(null)
  const reports = useRef<RetryLoop | null>(null)

  useEffect(() => {
    let current = true
    confirmations.current = retryLoop(async () => {
      let done = true
      for (const file of waiting.current) {
        if (!current) return true
        if (answered.current.has(file)) continue
        const [downloadId, sha256] = file.split('|')
        try {
          await postDownloadFetched(downloadId, { sha256 })
          answered.current.add(file)
          if (current) refreshLists()
        } catch (error) {
          // 409: the server prepares the file again, and its next `ready` asks once more.
          if (isRefusal(error) || errorStatus(error) === 409) answered.current.add(file)
          else done = false
        }
      }
      return done
    })
    reports.current = retryLoop(() => replayReports(bridge, account, () => current))
    const reconnected = () => {
      confirmations.current?.run()
      reports.current?.run()
    }
    const stopChanges = bridge.onChanged(change => {
      if (change.downloadId === null && sameAccount(change.account, account)) reports.current?.run()
    })
    const stopOutages = useLiveOutageStore.subscribe((state, previous) => {
      if (state.since === null && previous.since !== null) reconnected()
    })
    window.addEventListener('online', reconnected)
    reports.current.run()
    return () => {
      current = false
      confirmations.current?.stop()
      reports.current?.stop()
      stopChanges()
      stopOutages()
      window.removeEventListener('online', reconnected)
    }
  }, [account, bridge, refreshLists])

  useEffect(() => {
    waiting.current = unconfirmed === '' ? [] : unconfirmed.split(' ')
    for (const file of answered.current) {
      if (!waiting.current.includes(file)) answered.current.delete(file)
    }
    if (waiting.current.length > 0) confirmations.current?.run()
  }, [unconfirmed])
}
