import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../tests/test-utils'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import type { DownloadResource } from '@/shared/api-client/gen/endpoints'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import type { LiveSnapshot } from '@/shared/live/recovery'
import { synchronizeOwnership } from '@/shared/live/ownership'
import { downloadsLiveDescriptors } from '../live-descriptors'
import { DownloadsPage } from '../pages/DownloadsPage'

const { request } = vi.hoisted(() => ({ request: vi.fn() }))

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
  customInstance: request,
  blobInstance: vi.fn(),
}))

const VIDEO_ID = 'VideoPublicId00000001'
const DEVICE_ID = 'DevicePublicId0000001'
const DOWNLOAD_ID = 'DownloadPublicId00001'
const SHA = 'a'.repeat(64)

function localEntry(overrides: Partial<BaanderDownloadEntry> = {}): BaanderDownloadEntry {
  return {
    downloadId: DOWNLOAD_ID,
    videoPublicId: VIDEO_ID,
    title: 'A Ready Film',
    fileName: 'A Ready Film.mp4',
    folder: '/home/test/Videos/Baander',
    path: '/home/test/Videos/Baander/A Ready Film.mp4',
    url: `/api/downloads/${DOWNLOAD_ID}/file?chain=c&token=t`,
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

function serverRow(overrides: Partial<DownloadResource> = {}): DownloadResource {
  return {
    id: DOWNLOAD_ID,
    video: VIDEO_ID,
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
  } as DownloadResource
}

function makeBridge() {
  let downloads = [localEntry()]
  let folderTotalBytes = 2 * 1024 ** 3
  let freeBytes: number | null = 50 * 1024 ** 3
  const bridge = {
    claimDeviceId: vi.fn(() => 'test-device-id'),
    list: vi.fn(async () => ({
      folder: '/home/test/Videos/Baander',
      downloads,
      folderTotalBytes,
      freeBytes,
    })),
    startTransfer: vi.fn(async () => downloads[0]),
    pauseTransfer: vi.fn(async () => {
      downloads = downloads.map(entry => ({ ...entry, status: 'paused' as const, pauseReason: 'user' as const }))
      return downloads[0] ?? null
    }),
    resumeTransfer: vi.fn(async () => {
      downloads = downloads.map(entry => ({ ...entry, status: 'transferring' as const, pauseReason: null }))
      return downloads[0] ?? null
    }),
    deleteDownload: vi.fn(async () => {
      downloads = downloads.filter(entry => entry.downloadId !== DOWNLOAD_ID)
      folderTotalBytes = 0
      return true
    }),
    revealDownload: vi.fn(async () => true),
    readTracks: vi.fn(async () => null),
    enqueueProgress: vi.fn(async () => []),
    drainProgress: vi.fn(async () => []),
    ackProgress: vi.fn(async () => true),
    discardProgress: vi.fn(async () => true),
    getFolder: vi.fn(async () => '/home/test/Videos/Baander'),
    setFolder: vi.fn(async () => '/home/test/Videos/Baander'),
    onChanged: vi.fn(() => () => undefined),
    setDownloads(next: BaanderDownloadEntry[]) {
      downloads = next
    },
    setFreeBytes(next: number | null) {
      freeBytes = next
    },
    setFolderTotal(next: number) {
      folderTotalBytes = next
    },
  }
  return bridge
}

let bridge: ReturnType<typeof makeBridge>
let serverRows: DownloadResource[]

function serve(overrides?: (url: string, method: string, body: unknown) => unknown) {
  request.mockImplementation(async (url: string, options: { method?: string; body?: string } = {}) => {
    const method = options.method ?? 'GET'
    const body = options.body ? JSON.parse(options.body) as unknown : null
    if (overrides) {
      const custom = overrides(url, method, body)
      if (custom !== undefined) return custom
    }
    if (method === 'GET' && url === '/api/downloads') return { data: serverRows }
    if (method === 'POST' && url.endsWith('/fetched')) {
      const id = url.split('/')[3]
      const row = serverRows.find(item => item.id === id)
      if (row) {
        const fetched = { ...row, state: 'fetched' as const }
        serverRows = serverRows.map(item => item.id === id ? fetched : item)
        return { data: fetched }
      }
      return { data: null }
    }
    if (method === 'DELETE' && url.startsWith('/api/downloads/')) {
      const id = url.split('/')[3]
      const row = serverRows.find(item => item.id === id)
      serverRows = serverRows.filter(item => item.id !== id)
      return { data: row ? { ...row, state: 'cancelled', reason: 'member' } : null }
    }
    if (method === 'POST' && url.endsWith('/retry')) {
      const id = url.split('/')[3]
      const row = serverRows.find(item => item.id === id)
      const retried = row ? { ...row, state: 'queued' as const, reason: 'slot' as const } : null
      return { data: retried }
    }
    if (method === 'POST' && url.includes('/api/activity/videos/')) return { data: {} }
    throw new Error(`Unexpected ${method} ${url}`)
  })
}

beforeEach(() => {
  window.localStorage.clear()
  bridge = makeBridge()
  serverRows = [serverRow()]
  request.mockReset()
  serve()
  useAuthStore.setState({
    isAuthenticated: true,
    accessToken: 'token',
    refreshToken: 'refresh',
    user: { publicId: 'MemberPublicId00000001', email: 'member@baander.app', name: 'Member', roles: [] },
  })
  vi.stubGlobal('BaanderElectron', { downloads: bridge })
})

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
  synchronizeOwnership(null)
  useAuthStore.setState({ isAuthenticated: false, accessToken: null, refreshToken: null, user: null })
})

function renderPage() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
  })
  return render(
    <QueryClientProvider client={client}>
      <DownloadsPage />
    </QueryClientProvider>,
  )
}

describe('DownloadsPage', () => {
  it('renders no controls without the desktop bridge', () => {
    vi.unstubAllGlobals()
    const view = renderPage()
    expect(view.container).toBeEmptyDOMElement()
    expect(request).not.toHaveBeenCalled()
  })

  it('lists totals, free space and folder from the bridge manifest', async () => {
    bridge.setDownloads([])
    serverRows = []
    bridge.setFolderTotal(3 * 1024 ** 3)
    bridge.setFreeBytes(50 * 1024 ** 3)
    renderPage()

    expect(await screen.findByText('/home/test/Videos/Baander')).toBeInTheDocument()
    expect(screen.getByText('Total size')).toBeInTheDocument()
    expect(screen.getByText('3.0 GB')).toBeInTheDocument()
    expect(screen.getByText('Free space')).toBeInTheDocument()
    expect(screen.getByText('50.0 GB')).toBeInTheDocument()
  })

  it('asks for confirmation before deleting a ready row, removes the local file and deletes the server row', async () => {
    renderPage()

    expect(await screen.findByText('A Ready Film')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Delete' }))
    const dialog = await screen.findByRole('dialog', { name: 'Delete download' })
    expect(within(dialog).getByText(/A Ready Film/)).toBeInTheDocument()
    fireEvent.click(within(dialog).getByRole('button', { name: 'Delete' }))

    await waitFor(() => expect(bridge.deleteDownload).toHaveBeenCalledWith(
      expect.objectContaining({ userId: 'MemberPublicId00000001' }),
      DOWNLOAD_ID,
    ))
    await waitFor(() => expect(request.mock.calls.some(([url, options]) =>
      url === `/api/downloads/${DOWNLOAD_ID}` && (options as { method?: string }).method === 'DELETE')).toBe(true))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
  })

  it('pauses and resumes a transferring row through the bridge', async () => {
    bridge.setDownloads([localEntry({
      status: 'transferring',
      receivedBytes: 512 * 1024 ** 2,
      sizeBytes: 2 * 1024 ** 3,
    })])
    renderPage()

    expect(await screen.findByText('Transferring')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Pause transfer' }))
    await waitFor(() => expect(bridge.pauseTransfer).toHaveBeenCalledWith(
      expect.objectContaining({ userId: 'MemberPublicId00000001' }),
      DOWNLOAD_ID,
    ))
    expect(await screen.findByRole('button', { name: 'Resume transfer' })).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Resume transfer' }))
    await waitFor(() => expect(bridge.resumeTransfer).toHaveBeenCalled())
  })

  it('offers fetch again for a missing local file', async () => {
    bridge.setDownloads([localEntry({ status: 'missing' })])
    serverRows = [serverRow({ state: 'fetched', fetchedAt: '2026-12-22T10:02:00Z', purgeAfter: '2026-12-23T10:02:00Z' })]
    renderPage()

    expect(await screen.findByText('Missing')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Fetch again' }))
    await waitFor(() => expect(bridge.startTransfer).toHaveBeenCalledWith(expect.objectContaining({
      downloadId: DOWNLOAD_ID,
      url: `/api/downloads/${DOWNLOAD_ID}/file?chain=c&token=t`,
      sha256: SHA,
    })))
  })

  it('offers retry transfer for a checksum mismatch', async () => {
    bridge.setDownloads([localEntry({
      status: 'failed',
      failure: 'checksum_mismatch',
    })])
    renderPage()

    expect(await screen.findByText('Checksum mismatch')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Retry transfer' }))
    await waitFor(() => expect(bridge.startTransfer).toHaveBeenCalledWith(expect.objectContaining({
      downloadId: DOWNLOAD_ID,
      url: `/api/downloads/${DOWNLOAD_ID}/file?chain=c&token=t`,
      sha256: SHA,
    })))
  })

  it('refreshes a row when a downloads live hint arrives', async () => {
    synchronizeOwnership('downloads-live-test')
    const client = new OwnedQueryClient()
    client.setDefaultOptions({ queries: { retry: false, staleTime: Infinity } })
    const snapshot: LiveSnapshot = {
      status: 'current',
      authorityReady: true,
      families: ['downloads'],
      authorizationFingerprint: 'a'.repeat(16),
      health: { state: 'current', oldestPendingAgeMs: null },
    }
    const coordinator = new LiveQueryCoordinator(client, {
      getSnapshot: () => snapshot,
      subscribe: () => () => undefined,
      subscribeEvents: () => () => undefined,
      completeRecovery: () => undefined,
      resourceReadFailed: () => undefined,
    }, downloadsLiveDescriptors)
    client.setCoordinator(coordinator)
    const disposers = [client.attach(), coordinator.start()]
    bridge.setDownloads([])
    serverRows = [serverRow({
      state: 'queued',
      reason: 'slot',
      queuePosition: 2,
      progressPercent: 0,
      transferUrl: null,
      sha256: null,
    })]
    render(
      <QueryClientProvider client={client}>
        <DownloadsPage />
      </QueryClientProvider>,
    )

    try {
      expect(await screen.findByText('Waiting for a slot · Position 2')).toBeInTheDocument()
      serverRows = [serverRow({
        state: 'preparing',
        stage: 'video',
        reason: null,
        queuePosition: null,
        progressPercent: 42,
      })]
      await act(async () => {
        coordinator.hint(['downloads'])
      })
      await waitFor(() => expect(screen.getByText('Encoding video · 42%')).toBeInTheDocument())
    } finally {
      disposers.reverse().forEach(dispose => dispose())
      client.dispose()
    }
  })
})
