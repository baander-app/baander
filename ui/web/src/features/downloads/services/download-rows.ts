import type { DownloadResource } from '@/shared/api-client/gen/endpoints'
import { formatBytes } from '@/shared/utils/format-human'
import {
  downloadTitleText,
  pauseReasonText,
  serverReasonText,
  stageLabel,
  transferFailureText,
} from './download-presentation'

type RowView =
  | 'queued'
  | 'preparing'
  | 'paused'
  | 'failed'
  | 'to_fetch'
  | 'elsewhere'
  | 'transferring'
  | 'transfer_paused'
  | 'transfer_failed'
  | 'missing'
  | 'verified'
  | 'ended'

/** One download as the page lists it: the server's row, this desktop's entry, or both. */
export interface DownloadRow {
  id: string
  title: string
  server: DownloadResource | null
  local: BaanderDownloadEntry | null
  view: RowView
}

const LOCAL_VIEWS: Record<BaanderDownloadEntry['status'], RowView> = {
  transferring: 'transferring',
  paused: 'transfer_paused',
  failed: 'transfer_failed',
  missing: 'missing',
  ready: 'verified',
}

const ENDED_LABELS: Partial<Record<DownloadResource['state'], string>> = {
  cancelled: 'Cancelled',
  released: 'Released',
  expired: 'Expired',
}

function viewOf(server: DownloadResource | null, local: BaanderDownloadEntry | null, deviceId: string | null): RowView {
  const localView = local && LOCAL_VIEWS[local.status]
  if (server === null) return localView ?? 'ended'
  if (localView === 'verified') return localView
  switch (server.state) {
    case 'queued':
    case 'preparing':
    case 'paused':
    case 'failed':
      return server.state
    case 'ready':
    case 'fetched':
      return localView ?? (deviceId === null || server.device === deviceId ? 'to_fetch' : 'elsewhere')
    default:
      return localView === 'missing' ? localView : 'ended'
  }
}

/** The server's downloads, then the ones that only this desktop has, without those the member deleted. */
export function downloadRows(
  serverRows: readonly DownloadResource[],
  entries: readonly BaanderDownloadEntry[],
  deviceId: string | null,
): DownloadRow[] {
  const localById = new Map(entries.map(entry => [entry.downloadId, entry]))
  const listed = serverRows.map((server): DownloadRow => {
    const local = localById.get(server.id) ?? null
    return {
      id: server.id,
      title: downloadTitleText(server.title) ?? local?.title ?? (server.video ? `Video ${server.video}` : 'A deleted video'),
      server,
      local,
      view: viewOf(server, local, deviceId),
    }
  })
  const known = new Set(serverRows.map(row => row.id))
  const localOnly = entries.filter(entry => !known.has(entry.downloadId)).map((local): DownloadRow => ({
    id: local.downloadId,
    title: local.title,
    server: null,
    local,
    view: viewOf(null, local, deviceId),
  }))
  return [...listed, ...localOnly].filter(row =>
    !(row.view === 'ended' && row.server?.state === 'cancelled' && row.server.reason === 'member'))
}

export interface RowStatus {
  status: string
  detail: string | null
  percent: number | null
}

export function describeRow({ server, local, view }: DownloadRow, startRefused: boolean): RowStatus {
  switch (view) {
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
      return { status: 'Paused', detail: serverReasonText(server?.reason ?? 'live_playback'), percent: null }
    case 'failed':
      return { status: 'Failed', detail: serverReasonText(server?.reason), percent: null }
    case 'to_fetch':
      return {
        status: 'Ready',
        detail: startRefused
          ? 'The transfer could not start on this device'
          : server?.fileBytes != null ? formatBytes(server.fileBytes) : null,
        percent: null,
      }
    case 'elsewhere':
      return { status: 'Ready for another device', detail: 'That device fetches the file itself', percent: null }
    case 'transferring':
      return { status: 'Transferring', detail: local && receivedText(local), percent: local && transferPercent(local) }
    case 'transfer_paused':
      return { status: 'Paused', detail: pauseReasonText(local?.pauseReason ?? null), percent: null }
    case 'transfer_failed':
      return {
        status: local?.failure === 'checksum_mismatch' ? 'Checksum mismatch' : 'Failed',
        detail: transferFailureText(local?.failure ?? null),
        percent: null,
      }
    case 'missing':
      return { status: 'Missing', detail: 'The local file is missing.', percent: null }
    case 'verified':
      return { status: 'Downloaded', detail: formatBytes(local?.sizeBytes ?? 0), percent: null }
    case 'ended':
      return {
        status: (server && ENDED_LABELS[server.state]) ?? 'Removed',
        detail: serverReasonText(server?.reason),
        percent: null,
      }
  }
}

function receivedText({ receivedBytes, sizeBytes }: BaanderDownloadEntry): string {
  return sizeBytes > 0
    ? `${formatBytes(receivedBytes)} of ${formatBytes(sizeBytes)}`
    : `${formatBytes(receivedBytes)} received`
}

function transferPercent({ receivedBytes, sizeBytes }: BaanderDownloadEntry): number | null {
  return sizeBytes > 0 ? Math.max(0, Math.min(100, Math.round((receivedBytes / sizeBytes) * 100))) : null
}
