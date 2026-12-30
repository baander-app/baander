import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, cleanup, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../tests/test-utils'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import type { DownloadResource } from '@/shared/api-client/gen/endpoints'
import { DownloadsRuntime } from '../components/DownloadsRuntime'
import { DownloadsPage } from '../pages/DownloadsPage'
import {
  DEVICE_ID,
  DOWNLOAD_ID,
  MEMBER,
  SHA,
  VIDEO_ID,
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
let rows: DownloadResource[]
/** The statuses that the next requests to a path fail with; null is an answer that never came. */
let failures: Record<string, (number | null)[]>

/** The bodies of the POST requests to a path. */
function posts(path: string) {
  return request.mock.calls
    .filter(([url, options]) => options?.method === 'POST' && url === path)
    .map(([, options]) => JSON.parse(options.body) as Record<string, unknown>)
}

function listReads(): string[] {
  return request.mock.calls.map(([url]) => String(url)).filter(url => /^\/api\/downloads(\?|$)/.test(url))
}

const DEVICE_LIST = `/api/downloads?device=${DEVICE_ID}&list=kept`
const FETCHED = `/api/downloads/${DOWNLOAD_ID}/fetched`
const PROGRESS = `/api/activity/videos/${VIDEO_ID}/progress`

const report: BaanderOfflineProgressReport = {
  videoPublicId: VIDEO_ID,
  titleKind: 'episode',
  titleId: 'EpisodePublicId00001',
  positionSeconds: 40,
  action: 'pause',
  reportedAt: '2026-12-19T10:00:00Z',
}

beforeEach(() => {
  vi.useFakeTimers({ shouldAdvanceTime: true })
  window.localStorage.clear()
  bridge = desktopBridge()
  rows = [serverRow()]
  failures = {}
  request.mockReset()
  request.mockImplementation(async (url: string, options: { method?: string } = {}) => {
    const path = url.split('?')[0]
    const status = failures[path]?.shift()
    if (status !== undefined) {
      throw Object.assign(new Error('Request failed'), status === null ? {} : { response: { status, data: {} } })
    }
    if (path === '/api/devices') return { data: [{ publicId: DEVICE_ID, deviceId: 'test-device-id', name: 'Desktop' }] }
    if (path === '/api/downloads') return { data: rows }
    if (path === FETCHED) {
      rows = rows.map(row => ({ ...row, state: 'fetched' as const }))
      return { data: rows[0] }
    }
    if (path === PROGRESS) return { data: {} }
    throw new Error(`Unexpected ${options.method ?? 'GET'} ${url}`)
  })
  useAuthStore.setState({ isAuthenticated: true, accessToken: 'token', refreshToken: 'refresh', user: MEMBER })
  vi.stubGlobal('BaanderElectron', { downloads: bridge })
})

afterEach(() => {
  cleanup()
  vi.useRealTimers()
  vi.unstubAllGlobals()
  useAuthStore.setState({ isAuthenticated: false, accessToken: null, refreshToken: null, user: null })
})

function renderRuntime({ withPage = false } = {}) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  render(
    <MemoryRouter>
      <QueryClientProvider client={client}>
        <DownloadsRuntime />
        {withPage ? <DownloadsPage /> : null}
      </QueryClientProvider>
    </MemoryRouter>,
  )
  return {
    /** Reads the lists again, as a live update makes them. TanStack Query joins a first read that is still under way, so that ends before. */
    refresh: async () => {
      await waitFor(() => expect(client.isFetching()).toBe(0))
      await act(() => client.invalidateQueries({ queryKey: ['/api/downloads'] }))
    },
  }
}

const pass = (milliseconds: number) => act(() => vi.advanceTimersByTimeAsync(milliseconds))

describe('fetching', () => {
  it('starts one transfer for a download that becomes ready, with its title, its place and its file type', async () => {
    rows = [serverRow({ state: 'preparing', transferUrl: null, sha256: null })]
    const { refresh } = renderRuntime({ withPage: true })
    await waitFor(() => expect(screen.getByText('Preparing')).toBeInTheDocument())
    expect(bridge.startTransfer).not.toHaveBeenCalled()

    rows = [serverRow({
      title: {
        name: 'Pilot',
        kind: 'episode',
        id: 'EpisodePublicId00001',
        year: 2024,
        series: 'The Heist',
        seasonNumber: 1,
        episodeNumber: 2,
      },
      fileName: 'The Heist S01E02 Pilot.mkv',
      selection: { ...serverRow().selection, original: true, audioStreams: [1, 0], subtitles: ['s0'] },
    })]
    await refresh()

    await waitFor(() => expect(bridge.startTransfer).toHaveBeenCalledOnce())
    expect(bridge.startTransfer).toHaveBeenCalledWith({
      account: memberAccount(),
      downloadId: DOWNLOAD_ID,
      videoPublicId: VIDEO_ID,
      titleKind: 'episode',
      titleId: 'EpisodePublicId00001',
      title: 'The Heist · S01 E02 · Pilot',
      extension: 'mkv',
      url: `/api/downloads/${DOWNLOAD_ID}/file?chain=c&token=t`,
      sha256: SHA,
      original: true,
      sizeBytes: 2 * 1024 ** 3,
      tracks: [
        { kind: 'audio', default: true },
        { kind: 'audio', default: false },
        { kind: 'subtitle', default: true },
      ],
    })
    await refresh()
    await pass(2_000)
    expect(bridge.startTransfer).toHaveBeenCalledOnce()
  })

  it('asks only for the downloads of this device', async () => {
    renderRuntime()

    await waitFor(() => expect(listReads()).toEqual([DEVICE_LIST]))
  })

  it('waits for the manifest before it takes a file for absent', async () => {
    let answer: (list: BaanderDownloadList) => void = () => undefined
    bridge.list.mockReturnValue(new Promise(resolve => { answer = resolve }))
    renderRuntime()
    await waitFor(() => expect(listReads()).toHaveLength(1))
    await pass(100)
    expect(bridge.startTransfer).not.toHaveBeenCalled()

    await act(async () => answer({ folder: '', downloads: [localEntry()], folderTotalBytes: 0, freeBytes: null }))
    await pass(100)
    expect(bridge.startTransfer).not.toHaveBeenCalled()
  })

  it.each([
    ['the member paused', serverRow(), localEntry({ status: 'paused', pauseReason: 'user' })],
    ['lacks space', serverRow(), localEntry({ status: 'paused', pauseReason: 'low_space' })],
    ['did not verify', serverRow(), localEntry({ status: 'failed', failure: 'checksum_mismatch' })],
    ['went missing', serverRow(), localEntry({ status: 'missing' })],
    ['the server refused at the present address', serverRow(), localEntry({ status: 'failed', failure: 'http_error' })],
    ['the member fetched and removed', serverRow({ state: 'fetched' }), null],
  ])('leaves a transfer alone that %s', async (_name, row, entry) => {
    rows = [row]
    bridge.store(entry ? [entry] : [])
    renderRuntime()

    await waitFor(() => expect(listReads()).toHaveLength(1))
    await pass(100)
    expect(bridge.startTransfer).not.toHaveBeenCalled()
  })

  it.each([
    ['was interrupted', localEntry({ status: 'paused', pauseReason: 'interrupted' })],
    ['lost its connection', localEntry({ status: 'failed', failure: 'network_error' })],
    ['was refused in an earlier session', localEntry({
      status: 'failed',
      failure: 'http_error',
      url: `${memberAccount().serverOrigin}/api/downloads/${DOWNLOAD_ID}/file?chain=earlier&token=t`,
    })],
  ])('continues a transfer that %s with the present address', async (_name, entry) => {
    bridge.store([entry])
    renderRuntime()

    await waitFor(() => expect(bridge.startTransfer).toHaveBeenCalledOnce())
    expect(bridge.startTransfer.mock.calls[0]?.[0].url).toBe(serverRow().transferUrl)
  })

  it('does not fetch a deleted file again from a list that still has it', async () => {
    bridge.store([localEntry({ status: 'paused', pauseReason: 'user' })])
    renderRuntime()
    await waitFor(() => expect(listReads()).toHaveLength(1))
    await pass(100)

    await act(() => bridge.deleteDownload(memberAccount(), DOWNLOAD_ID))
    await pass(2_000)
    expect(bridge.startTransfer).not.toHaveBeenCalled()
  })

  it('tells the page about a transfer that could not start, and tries again with the next list', async () => {
    bridge.startTransfer.mockRejectedValueOnce(new Error('disk'))
    const { refresh } = renderRuntime({ withPage: true })
    expect(await screen.findByText('The transfer could not start on this device')).toBeInTheDocument()

    rows = [serverRow({ transferUrl: `/api/downloads/${DOWNLOAD_ID}/file?chain=next&token=t` })]
    await refresh()
    expect(await screen.findByText('Transferring')).toBeInTheDocument()
    expect(bridge.startTransfer).toHaveBeenCalledTimes(2)
  })

  it('reads the lists every 30 seconds while a download is queued, once with the page open', async () => {
    rows = [serverRow({ state: 'queued', reason: 'slot', transferUrl: null, sha256: null })]
    renderRuntime({ withPage: true })
    await waitFor(() => expect(listReads()).toHaveLength(2))

    await pass(30_000)
    expect(listReads()).toHaveLength(4)

    rows = [serverRow({ state: 'failed', reason: 'encode_failed', transferUrl: null, sha256: null })]
    await pass(30_000)
    expect(listReads()).toHaveLength(6)
    await pass(60_000)
    expect(listReads()).toHaveLength(6)
  })
})

describe('confirming', () => {
  it('reports a finished file with its SHA-256 once', async () => {
    bridge.store([localEntry()])
    const { refresh } = renderRuntime()

    await waitFor(() => expect(posts(FETCHED)).toEqual([{ sha256: SHA }]))
    await refresh()
    await pass(60_000)
    expect(posts(FETCHED)).toHaveLength(1)
  })

  it('repeats a report that failed, after longer and longer waits', async () => {
    failures[FETCHED] = [null, 503]
    bridge.store([localEntry()])
    renderRuntime()
    await waitFor(() => expect(posts(FETCHED)).toHaveLength(1))

    await pass(5_000)
    expect(posts(FETCHED)).toHaveLength(2)
    await pass(9_000)
    expect(posts(FETCHED)).toHaveLength(2)
    await pass(1_500)
    expect(posts(FETCHED)).toHaveLength(3)
    await pass(60_000)
    expect(posts(FETCHED)).toHaveLength(3)
  })

  it('repeats a failed report at once when the connection returns', async () => {
    failures[FETCHED] = [null]
    bridge.store([localEntry()])
    renderRuntime()
    await waitFor(() => expect(posts(FETCHED)).toHaveLength(1))

    act(() => { window.dispatchEvent(new Event('online')) })
    await waitFor(() => expect(posts(FETCHED)).toHaveLength(2))
  })

  it.each([409, 410, 422])('does not repeat a report that the server answered with %i', async (status) => {
    failures[FETCHED] = [status]
    bridge.store([localEntry()])
    renderRuntime()
    await waitFor(() => expect(posts(FETCHED)).toHaveLength(1))

    await pass(120_000)
    expect(posts(FETCHED)).toHaveLength(1)
  })
})

describe('offline viewing reports', () => {
  it('sends a report with its observed time and no source generation, whichever page is open', async () => {
    bridge.queueReports([report])
    renderRuntime()

    await waitFor(() => expect(bridge.ackProgress).toHaveBeenCalledWith(memberAccount(), VIDEO_ID, report.reportedAt))
    expect(posts(PROGRESS)).toEqual([{
      titleKind: 'episode',
      titleId: 'EpisodePublicId00001',
      positionSeconds: 40,
      action: 'pause',
      reportedAt: report.reportedAt,
    }])
  })

  it('sends a report that is queued while the app runs', async () => {
    renderRuntime()
    await waitFor(() => expect(bridge.drainProgress).toHaveBeenCalled())

    act(() => bridge.queueReports([report]))
    await waitFor(() => expect(posts(PROGRESS)).toHaveLength(1))
  })

  it.each([['no answer', null], ['a 503', 503], ['a 429', 429]])('keeps a report that got %s and sends it again', async (_name, status) => {
    failures[PROGRESS] = [status]
    bridge.queueReports([report])
    renderRuntime()
    await waitFor(() => expect(posts(PROGRESS)).toHaveLength(1))
    await pass(100)
    expect(bridge.ackProgress).not.toHaveBeenCalled()
    expect(bridge.discardProgress).not.toHaveBeenCalled()

    await pass(5_000)
    expect(posts(PROGRESS)).toHaveLength(2)
    expect(bridge.ackProgress).toHaveBeenCalledOnce()
  })

  it.each([403, 404])('drops a report that the server answers with %i and says so on the page', async (status) => {
    failures[PROGRESS] = [status]
    bridge.queueReports([report])
    renderRuntime({ withPage: true })

    expect(await screen.findByText(/viewing report was dropped/)).toBeInTheDocument()
    expect(bridge.discardProgress).toHaveBeenCalledWith(memberAccount(), VIDEO_ID, report.reportedAt)
    await pass(60_000)
    expect(posts(PROGRESS)).toHaveLength(1)
  })
})

describe('the session', () => {
  it('does nothing for a signed-out app', async () => {
    useAuthStore.setState({ isAuthenticated: false, accessToken: null, refreshToken: null, user: null })
    renderRuntime()
    await pass(1_000)

    expect(request).not.toHaveBeenCalled()
    expect(bridge.drainProgress).not.toHaveBeenCalled()
  })

  it('ends at sign-out and sends nothing more', async () => {
    failures[PROGRESS] = [503]
    bridge.queueReports([report])
    rows = []
    renderRuntime()
    await waitFor(() => expect(posts(PROGRESS)).toHaveLength(1))

    act(() => useAuthStore.setState({ isAuthenticated: false, accessToken: null, refreshToken: null, user: null }))
    act(() => bridge.queueReports([report]))
    await pass(120_000)
    expect(posts(PROGRESS)).toHaveLength(1)
  })

  it('works for the next member after a change of member', async () => {
    renderRuntime()
    await waitFor(() => expect(bridge.drainProgress).toHaveBeenCalledWith(memberAccount()))
    bridge.drainProgress.mockClear()

    act(() => useAuthStore.setState({ user: { ...MEMBER, publicId: 'OtherPublicId00000001' } }))
    await waitFor(() => expect(bridge.drainProgress).toHaveBeenCalled())
    expect(bridge.drainProgress.mock.calls.map(([account]) => account.userId)).not.toContain(MEMBER.publicId)
  })
})
