import type { DownloadResource } from '@/shared/api-client/gen/endpoints'
import type { DownloadAccount, DownloadBridge } from './download-bridge'

export interface DownloadTitleMetadata {
  titleKind: 'movie' | 'episode' | 'extra'
  titleId: string
}

export async function startTransferForDownload(
  bridge: DownloadBridge,
  account: DownloadAccount,
  row: DownloadResource,
  title?: string,
  titleMetadata?: DownloadTitleMetadata,
) {
  if ((row.state !== 'ready' && row.state !== 'fetched') || !row.transferUrl || !row.sha256 || !row.video) {
    return null
  }
  const tracks = row.selection.audioStreams.map((_stream, index) => ({
    kind: 'audio' as const,
    default: index === 0,
    label: `Audio ${index + 1}`,
    language: null,
  }))
  return bridge.startTransfer({
    account,
    downloadId: row.id,
    videoPublicId: row.video,
    ...(titleMetadata === undefined ? {} : titleMetadata),
    url: row.transferUrl,
    sha256: row.sha256,
    title: title && title.trim() !== '' ? title : row.video,
    extension: 'mp4',
    original: row.selection.original,
    sizeBytes: row.fileBytes,
    tracks,
  })
}
