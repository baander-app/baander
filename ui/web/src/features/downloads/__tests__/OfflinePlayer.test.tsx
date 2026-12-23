import { cleanup, fireEvent, screen, waitFor } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../tests/test-utils'
import { OfflinePlayerPage } from '../offline/OfflinePlayerPage'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useVideoPresentation } from '@/features/catalog/stores/video-presentation-store'

const { request } = vi.hoisted(() => ({ request: vi.fn() }))

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
  customInstance: request,
  blobInstance: vi.fn(),
}))

const ACCOUNT = { serverOrigin: 'https://media.baander.app', userId: 'UserPublicIdentity001' }
const DOWNLOAD_ID = 'DownloadPublicId00001'
const VIDEO_ID = 'VideoPublicIdentity001'
const TITLE_ID = 'EpisodePublicIdentity01'
const CUES = 'WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello offline\n'

function manifestEntry(): BaanderDownloadEntry {
  return {
    downloadId: DOWNLOAD_ID,
    videoPublicId: VIDEO_ID,
    titleKind: 'episode',
    titleId: TITLE_ID,
    title: 'Pilot',
    fileName: 'Pilot.mp4',
    folder: '/home/member/Videos/Baander',
    path: '/home/member/Videos/Baander/Pilot.mp4',
    url: `/api/downloads/${DOWNLOAD_ID}/file?chain=c&token=t`,
    extension: '.mp4',
    original: false,
    sha256: 'a'.repeat(64),
    status: 'ready',
    pauseReason: null,
    failure: null,
    sizeBytes: 1000,
    receivedBytes: 1000,
    etag: null,
    audioTracks: [
      { language: 'eng', label: 'English', default: true },
      { language: 'dan', label: 'Dansk', default: false },
    ],
    subtitleTracks: [
      { language: 'en', label: 'English subtitles', default: true, cues: CUES },
    ],
    chapters: [
      { title: 'Opening', start: 0, end: 30 },
      { title: 'Heist', start: 30, end: 120 },
    ],
    trackHints: [],
    createdAt: '2026-12-22T10:00:00Z',
    updatedAt: '2026-12-22T10:00:00Z',
  }
}

function media(): BaanderDownloadMedia {
  return {
    downloadId: DOWNLOAD_ID,
    url: `baander-media://download/${DOWNLOAD_ID}`,
    audioTracks: manifestEntry().audioTracks,
    subtitleTracks: manifestEntry().subtitleTracks,
    chapters: manifestEntry().chapters,
    resumePosition: null,
  }
}

function makeBridge(entry: BaanderDownloadEntry = manifestEntry()) {
  return {
    claimDeviceId: vi.fn(() => 'device-id'),
    accounts: vi.fn(async () => [ACCOUNT]),
    list: vi.fn(async (account: BaanderDownloadAccount) => ({
      folder: '/home/member/Videos/Baander',
      downloads: account.serverOrigin === ACCOUNT.serverOrigin ? [entry] : [],
      folderTotalBytes: entry.sizeBytes,
      freeBytes: 10 * 1024 ** 3,
    })),
    startTransfer: vi.fn(),
    pauseTransfer: vi.fn(),
    resumeTransfer: vi.fn(),
    deleteDownload: vi.fn(),
    revealDownload: vi.fn(),
    readTracks: vi.fn(async () => media()),
    enqueueProgress: vi.fn<(account: BaanderDownloadAccount, report: BaanderOfflineProgressReport) => Promise<BaanderOfflineProgressReport[]>>(async () => []),
    drainProgress: vi.fn<(account: BaanderDownloadAccount) => Promise<BaanderOfflineProgressReport[]>>(async () => []),
    ackProgress: vi.fn(async () => true),
    discardProgress: vi.fn(async () => true),
    getFolder: vi.fn(async () => '/home/member/Videos/Baander'),
    chooseFolder: vi.fn(async () => null),
    onChanged: vi.fn(() => () => undefined),
  }
}

let bridge: ReturnType<typeof makeBridge>
let audioTracks: Array<{ language: string; enabled: boolean }>

beforeEach(() => {
  request.mockReset()
  useAuthStore.setState({
    isAuthenticated: false,
    accessToken: 'expired-token',
    refreshToken: 'expired-refresh',
    user: null,
  })
  bridge = makeBridge()
  audioTracks = [
    { language: 'eng', enabled: true },
    { language: 'dan', enabled: false },
  ]
  vi.stubGlobal('BaanderElectron', { downloads: bridge })
  Object.defineProperty(URL, 'createObjectURL', { configurable: true, value: vi.fn(() => 'blob:offline-subtitles') })
  Object.defineProperty(URL, 'revokeObjectURL', { configurable: true, value: vi.fn() })
  const nativeTracks = new WeakMap<HTMLTrackElement, TextTrack>()
  Object.defineProperty(HTMLTrackElement.prototype, 'track', {
    configurable: true,
    get(this: HTMLTrackElement) {
      let track = nativeTracks.get(this)
      if (!track) {
        track = Object.assign(new EventTarget(), { mode: 'disabled', cues: [] }) as unknown as TextTrack
        nativeTracks.set(this, track)
      }
      return track
    },
  })
  Object.defineProperty(HTMLVideoElement.prototype, 'audioTracks', {
    configurable: true,
    get: () => audioTracks,
  })
  Object.defineProperty(HTMLElement.prototype, 'scrollIntoView', {
    configurable: true,
    value: vi.fn(),
  })
  Object.defineProperty(HTMLElement.prototype, 'hasPointerCapture', {
    configurable: true,
    value: vi.fn(() => false),
  })
})

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
  delete (HTMLVideoElement.prototype as { audioTracks?: unknown }).audioTracks
  delete (HTMLTrackElement.prototype as { track?: unknown }).track
  Reflect.deleteProperty(HTMLElement.prototype, 'scrollIntoView')
  Reflect.deleteProperty(HTMLElement.prototype, 'hasPointerCapture')
  useVideoPresentation.getState().select('')
})

function renderPlayer() {
  return render(
    <MemoryRouter initialEntries={[`/downloads/play/${DOWNLOAD_ID}?server=${encodeURIComponent(ACCOUNT.serverOrigin)}&user=${encodeURIComponent(ACCOUNT.userId)}`]}>
      <Routes>
        <Route path="/downloads/play/:downloadId" element={<OfflinePlayerPage />} />
        <Route path="/downloads" element={<p>Downloads list</p>} />
      </Routes>
    </MemoryRouter>,
  )
}

function positions(): number[] {
  return bridge.enqueueProgress.mock.calls.map(([, report]) => report.positionSeconds)
}

describe('OfflinePlayerPage', () => {
  it('plays an expired session download offline, chooses its second audio track, shows subtitles and chapters', async () => {
    const { container } = renderPlayer()

    const video = await screen.findByLabelText('Offline video Pilot') as HTMLVideoElement
    expect(video.getAttribute('src')).toBe(`baander-media://download/${DOWNLOAD_ID}`)
    expect(request).not.toHaveBeenCalled()
    Object.defineProperty(video, 'duration', { configurable: true, value: 120 })
    fireEvent(video, new Event('loadedmetadata'))
    expect(audioTracks).toEqual([
      { language: 'eng', enabled: true },
      { language: 'dan', enabled: false },
    ])

    fireEvent.click(screen.getByRole('button', { name: 'Settings' }))
    const audio = screen.getByRole('combobox', { name: 'Audio track' })
    fireEvent.keyDown(audio, { key: 'ArrowDown' })
    fireEvent.click(await screen.findByRole('option', { name: /Dansk/ }))
    await waitFor(() => expect(audioTracks[1]?.enabled).toBe(true))
    expect(audioTracks[0]?.enabled).toBe(false)

    const subtitles = screen.getByRole('combobox', { name: 'Subtitles' })
    fireEvent.keyDown(subtitles, { key: 'ArrowDown' })
    fireEvent.click(await screen.findByRole('option', { name: /English subtitles/ }))
    await waitFor(() => expect(video.querySelector('track')?.dataset.subtitleKey).toBe('offline-subtitle-0'))
    expect(video.querySelector('track')?.track.mode).toBe('showing')
    expect(URL.createObjectURL).toHaveBeenCalledWith(expect.any(Blob))

    const slider = screen.getByRole('slider', { name: 'Seek video' })
    const timeline = slider.closest('[data-slot="slider"]')?.parentElement as HTMLElement
    await waitFor(() => expect(timeline.querySelectorAll('[aria-hidden="true"] span')).toHaveLength(1))

    fireEvent.click(screen.getByRole('button', { name: 'Chapters' }))
    expect(screen.getByRole('button', { name: /Opening/ })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Heist/ })).toBeInTheDocument()
    expect(container.querySelector('video')).toBe(video)
  })

  it('queues pause and end observations for the signed-in account progress queue', async () => {
    renderPlayer()
    const video = await screen.findByLabelText('Offline video Pilot') as HTMLVideoElement
    fireEvent(video, new Event('play'))
    video.currentTime = 40
    fireEvent(video, new Event('pause'))

    await waitFor(() => expect(bridge.enqueueProgress).toHaveBeenCalledWith(
      ACCOUNT,
      expect.objectContaining({
        videoPublicId: VIDEO_ID,
        titleKind: 'episode',
        titleId: TITLE_ID,
        positionSeconds: 40,
        action: 'pause',
      }),
    ))
    const paused = bridge.enqueueProgress.mock.calls[0]?.[1] as BaanderOfflineProgressReport
    expect(Number.isNaN(Date.parse(paused.reportedAt))).toBe(false)

    Object.defineProperty(video, 'duration', { configurable: true, value: 120 })
    video.currentTime = 120
    fireEvent(video, new Event('ended'))
    await waitFor(() => expect(bridge.enqueueProgress).toHaveBeenCalledWith(
      ACCOUNT,
      expect.objectContaining({
        videoPublicId: VIDEO_ID,
        titleKind: 'episode',
        titleId: TITLE_ID,
        positionSeconds: 120,
        action: 'end',
      }),
    ))
  })

  it('starts where offline viewing stopped, without reporting that position anew', async () => {
    bridge.readTracks.mockResolvedValue({ ...media(), resumePosition: 45 })
    renderPlayer()
    const video = await screen.findByLabelText('Offline video Pilot') as HTMLVideoElement
    Object.defineProperty(video, 'duration', { configurable: true, value: 120 })

    fireEvent(video, new Event('loadedmetadata'))
    fireEvent(video, new Event('seeked'))
    expect(video.currentTime).toBe(45)
    expect(screen.getByText('0:45 / 2:00')).toBeInTheDocument()
    expect(bridge.enqueueProgress).not.toHaveBeenCalled()

    video.currentTime = 10
    fireEvent(video, new Event('seeked'))
    fireEvent(video, new Event('loadedmetadata'))
    expect(video.currentTime).toBe(10)
    expect(positions()).toEqual([10])
  })

  it('goes on reporting after a jump back, and when the member leaves a playing video', async () => {
    const view = renderPlayer()
    const video = await screen.findByLabelText('Offline video Pilot') as HTMLVideoElement
    Object.defineProperty(video, 'paused', { configurable: true, value: false })
    const reach = (position: number) => {
      video.currentTime = position
      fireEvent(video, new Event('timeupdate'))
    }
    video.currentTime = 1000
    fireEvent(video, new Event('play'))
    reach(1010)
    reach(1030)
    reach(500)
    reach(510)
    expect(positions()).toEqual([1030, 500])

    view.unmount()
    expect(positions()).toEqual([1030, 500, 510])
  })

  it('shows no language that the file does not name', async () => {
    const [english, danish] = manifestEntry().audioTracks
    bridge.readTracks.mockResolvedValue({
      ...media(),
      audioTracks: [{ ...english, language: 'und', label: 'Commentary' }, danish],
    })
    renderPlayer()
    fireEvent.click(await screen.findByRole('button', { name: 'Settings' }))
    fireEvent.keyDown(screen.getByRole('combobox', { name: 'Audio track' }), { key: 'ArrowDown' })

    expect(await screen.findByRole('option', { name: /Commentary/ })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: /und/ })).not.toBeInTheDocument()
  })
})
