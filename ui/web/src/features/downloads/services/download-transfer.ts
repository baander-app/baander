import type { DownloadResource } from '@/shared/api-client/gen/endpoints'
import type { DownloadAccount, DownloadBridge } from './download-bridge'
import { downloadTitleText } from './download-presentation'

/** Whether the server holds the download's file and names where to fetch it. */
export function canTransfer(row: DownloadResource): boolean {
  return (row.state === 'ready' || row.state === 'fetched') && row.transferUrl !== null && row.sha256 !== null
}

/** The address of the row's file as the desktop's manifest keeps it. */
export function transferAddress(account: DownloadAccount, row: DownloadResource): string | null {
  return row.transferUrl === null ? null : new URL(row.transferUrl, account.serverOrigin).href
}

/**
 * Starts the transfer of a row's file, or continues the one that `local` describes with the row's
 * address. `local` also names the file when the server no longer knows its title.
 */
export async function startTransferForDownload(
  bridge: DownloadBridge,
  account: DownloadAccount,
  row: DownloadResource,
  local?: BaanderDownloadEntry | null,
): Promise<BaanderDownloadEntry | null> {
  const videoPublicId = row.video ?? local?.videoPublicId
  if (!canTransfer(row) || !row.transferUrl || !row.sha256 || !videoPublicId) return null
  const { audioStreams, subtitles, original } = row.selection
  const titleKind = row.title?.kind ?? local?.titleKind
  const titleId = row.title?.id ?? local?.titleId
  const extension = /\.([0-9a-z]+)$/i.exec(row.fileName ?? '')?.[1].toLowerCase()
  return bridge.startTransfer({
    account,
    downloadId: row.id,
    videoPublicId,
    ...(titleKind === undefined || titleId === undefined ? {} : { titleKind, titleId }),
    url: row.transferUrl,
    sha256: row.sha256,
    title: downloadTitleText(row.title) ?? local?.title ?? videoPublicId,
    ...(extension === undefined ? {} : { extension }),
    original,
    sizeBytes: row.fileBytes,
    tracks: [
      ...audioStreams.map((_stream, index) => ({ kind: 'audio' as const, default: index === 0 })),
      ...subtitles.map((_key, index) => ({ kind: 'subtitle' as const, default: index === 0 })),
    ],
  })
}
