import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { AxiosError, AxiosHeaders } from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../tests/test-utils'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import type { DownloadResource } from '@/shared/api-client/gen/endpoints'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import type { LiveSnapshot } from '@/shared/live/recovery'
import { useLiveOutageStore } from '@/shared/live/outage-store'
import { synchronizeOwnership } from '@/shared/live/ownership'
import { downloadsLiveDescriptors } from '../live-descriptors'
import { DownloadsPage } from '../pages/DownloadsPage'
import {
  DEVICE_ID,
  DOWNLOAD_ID,
  FOLDER,
  MEMBER,
  SHA,
  desktopBridge,
  localEntry,
  memberAccount,
  serverRow,
} from './download-fixtures'

const { request } = vi.hoisted(() => ({ request: vi.fn() }))

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
  customInstance: request,
  blobInstance: vi.fn(),
}))

let bridge: ReturnType<typeof desktopBridge>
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
    if (method === 'GET' && url === '/api/devices') {
      return { data: [{ publicId: DEVICE_ID, deviceId: 'test-device-id', name: 'Desktop' }] }
    }
    if (method === 'DELETE' && url.startsWith('/api/downloads/')) {
      serverRows = serverRows.map(row => ({ ...row, state: 'cancelled' as const, reason: 'member' as const }))
      return { data: serverRows[0] }
    }
    if (method === 'POST' && url.endsWith('/retry')) {
      serverRows = serverRows.map(row => ({ ...row, state: 'queued' as const, reason: 'slot' as const }))
      return { data: serverRows[0] }
    }
    throw new Error(`Unexpected ${method} ${url}`)
  })
}

beforeEach(() => {
  window.localStorage.clear()
  bridge = desktopBridge([localEntry()])
  serverRows = [serverRow()]
  request.mockReset()
  serve()
  useAuthStore.setState({
    isAuthenticated: true,
    accessToken: 'token',
    refreshToken: 'refresh',
    user: MEMBER,
  })
  vi.stubGlobal('BaanderElectron', { downloads: bridge })
})

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
  synchronizeOwnership(null)
  useLiveOutageStore.getState().end()
  signOut()
})

function renderPage() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
  })
  return render(
    <MemoryRouter initialEntries={['/downloads']}>
      <QueryClientProvider client={client}>
        <Routes>
          <Route path="/downloads" element={<DownloadsPage />} />
          <Route path="/" element={<p>Library home</p>} />
        </Routes>
      </QueryClientProvider>
    </MemoryRouter>,
  )
}

function signOut() {
  useAuthStore.setState({ isAuthenticated: false, accessToken: null, refreshToken: null, user: null })
}

function requested(method: string, path: string): boolean {
  return request.mock.calls.some(([url, options]) => url === path && (options?.method ?? 'GET') === method)
}

function failure(status: number, reason?: string) {
  const config = { headers: new AxiosHeaders() }
  return new AxiosError('Request failed', 'ERR_BAD_REQUEST', config, undefined, {
    data: { error: { code: status, message: 'Request refused', ...(reason ? { details: { reason } } : {}) } },
    status,
    statusText: '',
    headers: {},
    config,
  })
}

describe('DownloadsPage', () => {
  it('says without the desktop bridge where downloads are, and leads back to the library', () => {
    vi.unstubAllGlobals()
    renderPage()

    expect(screen.getByRole('heading', { name: 'Downloads', level: 1 })).toBeInTheDocument()
    expect(screen.getByText(/Downloads are in the Bånder desktop app/)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Back to library' })).toHaveAttribute('href', '/')
    expect(screen.queryByRole('button')).toBeNull()
    expect(request).not.toHaveBeenCalled()
  })

  it('lists totals, free space and folder from the bridge manifest', async () => {
    bridge = desktopBridge()
    vi.stubGlobal('BaanderElectron', { downloads: bridge })
    serverRows = []
    renderPage()

    expect(await screen.findByText(FOLDER)).toBeInTheDocument()
    expect(screen.getByText('Total size')).toBeInTheDocument()
    expect(screen.getByText('3.0 GB')).toBeInTheDocument()
    expect(screen.getByText('Free space')).toBeInTheDocument()
    expect(screen.getByText('50.0 GB')).toBeInTheDocument()
    expect(await screen.findByText('No downloads yet.')).toBeInTheDocument()
  })

  it('says that it loads until both lists have been read', async () => {
    bridge.store([])
    let answer: (value: unknown) => void = () => undefined
    serve((url, method) => (method === 'GET' && url === '/api/downloads'
      ? new Promise(resolve => { answer = resolve })
      : undefined))
    renderPage()

    expect(await screen.findByText(FOLDER)).toBeInTheDocument()
    expect(screen.getByRole('status', { name: 'Loading downloads' })).toBeInTheDocument()
    expect(screen.queryByText('No downloads yet.')).not.toBeInTheDocument()

    await act(async () => answer({ data: [] }))
    expect(await screen.findByText('No downloads yet.')).toBeInTheDocument()
    expect(screen.queryByRole('status', { name: 'Loading downloads' })).not.toBeInTheDocument()
  })

  it('lists this device’s downloads while the server cannot be reached', async () => {
    serve((url, method) => (method === 'GET' && url === '/api/downloads' ? new Promise(() => undefined) : undefined))
    useLiveOutageStore.getState().begin(1)
    renderPage()

    expect(await screen.findByText('A Ready Film')).toBeInTheDocument()
    expect(screen.getByText(/server cannot be reached/i)).toBeInTheDocument()
    expect(screen.queryByRole('status', { name: 'Loading downloads' })).not.toBeInTheDocument()
  })

  it('does not call a list empty that could not be read', async () => {
    bridge.store([])
    serve((url, method) => {
      if (method === 'GET' && url === '/api/downloads') throw failure(500)
      return undefined
    })
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('Could not load your downloads')
    expect(screen.queryByText('No downloads yet.')).not.toBeInTheDocument()
  })

  it('names a download after its series, season and episode', async () => {
    bridge.store([])
    serverRows = [serverRow({
      title: {
        name: 'Pilot',
        kind: 'episode',
        id: 'EpisodePublicId00001',
        year: null,
        series: 'The Heist',
        seasonNumber: 1,
        episodeNumber: 2,
      },
    })]
    renderPage()

    expect(await screen.findByText('The Heist · S01 E02 · Pilot')).toBeInTheDocument()
  })

  it('leads back to the library while signed in', async () => {
    renderPage()

    fireEvent.click(await screen.findByRole('link', { name: 'Back to library' }))
    expect(await screen.findByText('Library home')).toBeInTheDocument()
  })

  it('asks for confirmation before deleting a ready row, releases the server’s copy and removes the local file', async () => {
    renderPage()

    expect(await screen.findByText('A Ready Film')).toBeInTheDocument()
    fireEvent.click(await screen.findByRole('button', { name: 'Delete' }))
    const dialog = await screen.findByRole('dialog', { name: 'Delete download' })
    expect(within(dialog).getByText(/A Ready Film/)).toBeInTheDocument()
    fireEvent.click(within(dialog).getByRole('button', { name: 'Delete' }))

    await waitFor(() => expect(bridge.deleteDownload).toHaveBeenCalledWith(memberAccount(), DOWNLOAD_ID))
    expect(requested('DELETE', `/api/downloads/${DOWNLOAD_ID}`)).toBe(true)
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(await screen.findByText('No downloads yet.')).toBeInTheDocument()
  })

  it('keeps the local file when the server does not release its copy', async () => {
    serve((_url, method) => {
      if (method === 'DELETE') throw failure(503)
      return undefined
    })
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: 'Delete' }))
    fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }))

    expect(await screen.findByRole('alert')).toBeInTheDocument()
    expect(bridge.deleteDownload).not.toHaveBeenCalled()
    expect(screen.getByText('A Ready Film')).toBeInTheDocument()
  })

  it('says so when the local file cannot be deleted', async () => {
    bridge.deleteDownload.mockRejectedValueOnce(new Error('EACCES'))
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: 'Delete' }))
    fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Could not delete the download')
    expect(screen.getByText('A Ready Film')).toBeInTheDocument()
  })

  it('pauses a transfer, and resumes it with the server’s present address', async () => {
    bridge.store([localEntry({
      status: 'transferring',
      receivedBytes: 512 * 1024 ** 2,
      url: `${memberAccount().serverOrigin}/api/downloads/${DOWNLOAD_ID}/file?chain=earlier&token=t`,
    })])
    renderPage()

    expect(await screen.findByText('512.0 MB of 2.0 GB')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Pause transfer' }))
    await waitFor(() => expect(bridge.pauseTransfer).toHaveBeenCalledWith(memberAccount(), DOWNLOAD_ID))
    fireEvent.click(await screen.findByRole('button', { name: 'Resume transfer' }))
    await waitFor(() => expect(bridge.startTransfer).toHaveBeenCalledWith(expect.objectContaining({
      downloadId: DOWNLOAD_ID,
      url: serverRow().transferUrl,
    })))
    expect(bridge.resumeTransfer).not.toHaveBeenCalled()
  })

  it('shows what has arrived of a file whose size is unknown', async () => {
    bridge.store([localEntry({ status: 'transferring', receivedBytes: 512 * 1024 ** 2, sizeBytes: 0 })])
    renderPage()

    expect(await screen.findByText('512.0 MB received')).toBeInTheDocument()
  })

  it.each([
    ['went missing', localEntry({ status: 'missing', titleKind: 'movie', titleId: 'MoviePublicId00000001' })],
    ['was removed after its fetch', null],
  ])('offers fetch again for a file that %s while the server still has it', async (_name, entry) => {
    bridge.store(entry ? [entry] : [])
    serverRows = [serverRow({ state: 'fetched', fetchedAt: '2026-12-22T10:02:00Z', purgeAfter: '2026-12-23T10:02:00Z' })]
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: 'Fetch again' }))
    await waitFor(() => expect(bridge.startTransfer).toHaveBeenCalledWith(expect.objectContaining({
      downloadId: DOWNLOAD_ID,
      title: 'A Ready Film',
      titleKind: 'movie',
      titleId: 'MoviePublicId00000001',
      url: `/api/downloads/${DOWNLOAD_ID}/file?chain=c&token=t`,
      sha256: SHA,
    })))
  })

  it('releases the server’s copy when a missing file is removed, so that nothing fetches it again', async () => {
    bridge.store([localEntry({ status: 'missing' })])
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: 'Remove' }))
    await waitFor(() => expect(requested('DELETE', `/api/downloads/${DOWNLOAD_ID}`)).toBe(true))
    await waitFor(() => expect(bridge.deleteDownload).toHaveBeenCalledWith(memberAccount(), DOWNLOAD_ID))
    expect(await screen.findByText('No downloads yet.')).toBeInTheDocument()
  })

  it('takes a removed download off the list although the server still lists its end', async () => {
    bridge.store([localEntry({ status: 'missing' })])
    serverRows = [serverRow({ state: 'expired', transferUrl: null, sha256: null })]
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: 'Remove' }))
    expect(await screen.findByText('No downloads yet.')).toBeInTheDocument()
    expect(requested('DELETE', `/api/downloads/${DOWNLOAD_ID}`)).toBe(false)
  })

  it.each([
    ['checksum_mismatch', 'Checksum mismatch'],
    ['folder_unavailable', 'The file could not be written to the downloads folder'],
    ['size_exceeded', 'The server sent more than the size of the file'],
  ] as const)('offers retry transfer after %s', async (reason, text) => {
    bridge.store([localEntry({ status: 'failed', failure: reason })])
    renderPage()

    expect(await screen.findByText(text)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Retry transfer' }))
    await waitFor(() => expect(bridge.startTransfer).toHaveBeenCalledWith(expect.objectContaining({
      downloadId: DOWNLOAD_ID,
      url: `/api/downloads/${DOWNLOAD_ID}/file?chain=c&token=t`,
      sha256: SHA,
    })))
  })

  it('shows another device’s download as such, without a way to fetch it', async () => {
    bridge.store([])
    serverRows = [serverRow({ device: 'DevicePublicId0000002' })]
    renderPage()

    expect(await screen.findByText('Ready for another device')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Fetch/ })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Delete' })).toBeInTheDocument()
  })

  it.each([
    ['rate_too_low', 'The target size or bitrate leaves no room for the video beside its audio'],
    ['source_changed', 'Source changed'],
  ])('says why the server refuses to prepare a failed download again: %s', async (reason, text) => {
    bridge.store([])
    serverRows = [serverRow({ state: 'failed', reason: 'encode_failed', transferUrl: null, sha256: null })]
    serve((url, method) => {
      if (method === 'POST' && url.endsWith('/retry')) throw failure(409, reason)
      return undefined
    })
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: 'Retry' }))
    expect(await screen.findByRole('alert')).toHaveTextContent(text)
  })

  it('changes the downloads folder through the desktop’s own dialog', async () => {
    renderPage()
    fireEvent.click(await screen.findByRole('button', { name: 'Change folder' }))

    await waitFor(() => expect(bridge.chooseFolder).toHaveBeenCalledWith())
    await waitFor(() => expect(bridge.list.mock.calls.length).toBeGreaterThan(1))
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
    bridge.store([])
    serverRows = [serverRow({
      state: 'queued',
      reason: 'slot',
      queuePosition: 2,
      progressPercent: 0,
      transferUrl: null,
      sha256: null,
    })]
    render(
      <MemoryRouter>
        <QueryClientProvider client={client}>
          <DownloadsPage />
        </QueryClientProvider>
      </MemoryRouter>,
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

  it('lists both accounts before showing any account\'s downloads', async () => {
    const first = { serverOrigin: 'https://media.baander.app', userId: 'AccountIdentity0000001' }
    const second = { serverOrigin: 'https://media.baander.app', userId: 'AccountIdentity0000002' }
    bridge.accounts.mockResolvedValue([first, second])
    signOut()
    renderPage()

    expect(await screen.findByRole('heading', { name: 'Choose an account' })).toBeInTheDocument()
    const firstButton = screen.getByRole('button', { name: /AccountIdentity0000001/ })
    expect(screen.getByRole('button', { name: /AccountIdentity0000002/ })).toBeInTheDocument()
    expect(screen.queryByText('A Ready Film')).not.toBeInTheDocument()

    fireEvent.click(firstButton)
    expect(await screen.findByText('A Ready Film')).toBeInTheDocument()
    expect(bridge.list).toHaveBeenCalledWith(first)
  })

  it('opens the member’s own list when this device holds only another member’s files', async () => {
    const other = { ...memberAccount(), userId: 'AccountIdentity0000002' }
    bridge.accounts.mockResolvedValue([other])
    serverRows = [serverRow({ state: 'preparing', stage: 'video', progressPercent: 42, transferUrl: null, sha256: null })]
    bridge.list.mockImplementation(async account => ({
      folder: FOLDER,
      downloads: account.userId === other.userId ? [localEntry({ title: 'Another Member’s Film', downloadId: 'DownloadPublicId00002' })] : [],
      folderTotalBytes: 0,
      freeBytes: null,
    }))
    renderPage()

    expect(await screen.findByText('Encoding video · 42%')).toBeInTheDocument()
    expect(screen.queryByText('Another Member’s Film')).not.toBeInTheDocument()

    fireEvent.click(await screen.findByRole('button', { name: 'Choose another account' }))
    fireEvent.click(await screen.findByRole('button', { name: new RegExp(other.userId) }))
    expect(await screen.findByText('Another Member’s Film')).toBeInTheDocument()
    expect(screen.queryByText('Encoding video · 42%')).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Back to library' })).toBeInTheDocument()
  })
})
