import { vi } from 'vitest'
import type { DownloadResource } from '@/shared/api-client/gen/endpoints'

export const VIDEO_ID = 'VideoPublicId00000001'
export const DEVICE_ID = 'DevicePublicId0000001'
export const DOWNLOAD_ID = 'DownloadPublicId00001'
export const MEMBER_ID = 'MemberPublicId00000001'
export const SHA = 'a'.repeat(64)
export const FOLDER = '/home/test/Videos/Baander'
export const MEMBER = { publicId: MEMBER_ID, email: 'member@baander.app', name: 'Member', roles: [] }

export function memberAccount(): BaanderDownloadAccount {
  return { serverOrigin: new URL(window.__BAANDER_API_URL__ || window.location.origin).origin, userId: MEMBER_ID }
}

export function localEntry(overrides: Partial<BaanderDownloadEntry> = {}): BaanderDownloadEntry {
  return {
    downloadId: DOWNLOAD_ID,
    videoPublicId: VIDEO_ID,
    title: 'A Ready Film',
    fileName: 'A Ready Film.mp4',
    folder: FOLDER,
    path: `${FOLDER}/A Ready Film.mp4`,
    url: `${memberAccount().serverOrigin}/api/downloads/${DOWNLOAD_ID}/file?chain=c&token=t`,
    extension: '.mp4',
    original: false,
    sha256: SHA,
    status: 'ready',
    pauseReason: null,
    failure: null,
    sizeBytes: 2 * 1024 ** 3,
    receivedBytes: 2 * 1024 ** 3,
    etag: null,
    audioTracks: [],
    subtitleTracks: [],
    chapters: [],
    trackHints: [],
    createdAt: '2026-12-22T10:00:00Z',
    updatedAt: '2026-12-22T10:00:00Z',
    ...overrides,
  }
}

export function serverRow(overrides: Partial<DownloadResource> = {}): DownloadResource {
  return {
    id: DOWNLOAD_ID,
    video: VIDEO_ID,
    title: {
      name: 'A Ready Film',
      kind: 'movie',
      id: 'MoviePublicId00000001',
      year: 2024,
      series: null,
      seasonNumber: null,
      episodeNumber: null,
    },
    fileName: 'A Ready Film (2024).mp4',
    device: DEVICE_ID,
    state: 'ready',
    stage: null,
    reason: null,
    progressPercent: 100,
    queuePosition: null,
    selection: {
      original: false,
      resolution: '1080p',
      videoCodec: 'h264',
      rateMode: 'quality',
      rateValue: 3,
      audioStreams: [0],
      subtitles: [],
      burnInSubtitle: null,
      keepHdr: false,
    },
    estimate: null,
    fileBytes: 2 * 1024 ** 3,
    sha256: SHA,
    transferUrl: `/api/downloads/${DOWNLOAD_ID}/file?chain=c&token=t`,
    createdAt: '2026-12-22T10:00:00Z',
    queuedAt: '2026-12-22T10:00:00Z',
    readyAt: '2026-12-22T10:01:00Z',
    fetchedAt: null,
    purgeAfter: null,
    ...overrides,
  }
}

type Bridge = NonNullable<NonNullable<Window['BaanderElectron']>['downloads']>
type ChangeListener = (change: BaanderDownloadChange) => void

/** The desktop's downloads bridge over a manifest that a test sets and announces. */
export function desktopBridge(entries: BaanderDownloadEntry[] = []) {
  let downloads = entries
  let reports: BaanderOfflineProgressReport[] = []
  const listeners = new Set<ChangeListener>()
  const announce = (downloadId: string | null) => {
    for (const listener of listeners) listener({ account: memberAccount(), downloadId, downloads })
  }
  const update = (downloadId: string, change: Partial<BaanderDownloadEntry>) => {
    downloads = downloads.map(entry => (entry.downloadId === downloadId ? { ...entry, ...change } : entry))
    announce(downloadId)
    return downloads.find(entry => entry.downloadId === downloadId) ?? null
  }
  return {
    claimDeviceId: vi.fn(() => 'test-device-id'),
    accounts: vi.fn(async (): Promise<BaanderDownloadAccount[]> => [memberAccount()]),
    list: vi.fn<Bridge['list']>(async () => ({
      folder: FOLDER,
      downloads,
      folderTotalBytes: 3 * 1024 ** 3,
      freeBytes: 50 * 1024 ** 3,
    })),
    startTransfer: vi.fn(async (request: BaanderStartDownloadTransferRequest) => {
      const entry = localEntry({
        ...downloads.find(item => item.downloadId === request.downloadId),
        downloadId: request.downloadId,
        title: request.title,
        url: new URL(request.url, request.account.serverOrigin).href,
        status: 'transferring',
        pauseReason: null,
        failure: null,
        receivedBytes: 0,
      })
      downloads = [...downloads.filter(item => item.downloadId !== request.downloadId), entry]
      announce(request.downloadId)
      return entry
    }),
    pauseTransfer: vi.fn(async (_account: BaanderDownloadAccount, id: string) =>
      update(id, { status: 'paused', pauseReason: 'user' })),
    resumeTransfer: vi.fn(async (_account: BaanderDownloadAccount, id: string) =>
      update(id, { status: 'transferring', pauseReason: null })),
    deleteDownload: vi.fn(async (_account: BaanderDownloadAccount, id: string) => {
      downloads = downloads.filter(entry => entry.downloadId !== id)
      announce(id)
      return true
    }),
    revealDownload: vi.fn(async () => true),
    readTracks: vi.fn(async () => null),
    enqueueProgress: vi.fn(async () => reports),
    drainProgress: vi.fn<Bridge['drainProgress']>(async () => reports),
    ackProgress: vi.fn<Bridge['ackProgress']>(async (_account, videoPublicId) => {
      reports = reports.filter(report => report.videoPublicId !== videoPublicId)
      announce(null)
      return true
    }),
    discardProgress: vi.fn<Bridge['discardProgress']>(async (_account, videoPublicId) => {
      reports = reports.filter(report => report.videoPublicId !== videoPublicId)
      announce(null)
      return true
    }),
    getFolder: vi.fn(async () => FOLDER),
    chooseFolder: vi.fn(async (): Promise<string | null> => null),
    onChanged: vi.fn((listener: ChangeListener) => {
      listeners.add(listener)
      return () => { listeners.delete(listener) }
    }),

    /** Replaces the manifest's entries, as the main process does before it announces them. */
    store(next: BaanderDownloadEntry[]) {
      downloads = next
      announce(next.at(0)?.downloadId ?? DOWNLOAD_ID)
    },
    queueReports(next: BaanderOfflineProgressReport[]) {
      reports = next
      announce(null)
    },
  }
}
