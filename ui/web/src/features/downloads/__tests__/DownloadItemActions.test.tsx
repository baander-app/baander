import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, fireEvent, screen, waitFor } from '@testing-library/react'
import { AxiosError, AxiosHeaders } from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../tests/test-utils'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import type {
  DownloadChoicesResource,
  DownloadPresetResource,
  DownloadResource,
} from '@/shared/api-client/gen/endpoints'
import { useDownloadItemActions } from '../hooks/use-download-item-actions'

const { request } = vi.hoisted(() => ({ request: vi.fn() }))

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
  customInstance: request,
  blobInstance: vi.fn(),
}))

const VIDEO_ID = 'VideoPublicId00000001'
const DEVICE_ID = 'DevicePublicId0000001'
const PRESET_ID = 'PresetPublicId0000001'

function makeBridge() {
  const entry = {
    downloadId: 'DownloadPublicId00001',
    videoPublicId: VIDEO_ID,
    title: 'Fixture Film',
    fileName: 'Fixture Film.mp4',
    folder: '/home/test/Videos/Baander',
    path: '/home/test/Videos/Baander/Fixture Film.mp4',
    url: `/api/downloads/DownloadPublicId00001/file?chain=c&token=t`,
    extension: '.mp4',
    original: false,
    sha256: 'a'.repeat(64),
    status: 'ready' as const,
    pauseReason: null,
    failure: null,
    sizeBytes: 1000,
    receivedBytes: 1000,
    etag: null,
    audioTracks: [],
    subtitleTracks: [],
    chapters: [],
    trackHints: [],
    createdAt: '2026-12-22T10:00:00Z',
    updatedAt: '2026-12-22T10:00:00Z',
  }
  return {
    claimDeviceId: vi.fn(() => 'test-device-id'),
    list: vi.fn(async () => ({
      folder: '/home/test/Videos/Baander',
      downloads: [],
      folderTotalBytes: 0,
      freeBytes: 10 * 1024 ** 3,
    })),
    startTransfer: vi.fn(async () => entry),
    pauseTransfer: vi.fn(async () => entry),
    resumeTransfer: vi.fn(async () => entry),
    deleteDownload: vi.fn(async () => true),
    revealDownload: vi.fn(async () => true),
    readTracks: vi.fn(async () => null),
    enqueueProgress: vi.fn(async () => []),
    drainProgress: vi.fn(async () => []),
    ackProgress: vi.fn(async () => true),
    discardProgress: vi.fn(async () => true),
    getFolder: vi.fn(async () => '/home/test/Videos/Baander'),
    setFolder: vi.fn(async () => '/home/test/Videos/Baander'),
    onChanged: vi.fn(() => () => undefined),
  }
}

function choicesFixture(): DownloadChoicesResource {
  return {
    video: VIDEO_ID,
    original: { available: false, reason: 'disc_title' },
    resolutions: [{ id: '1080p', width: 1920, height: 1080, available: true, reason: null }],
    codecs: [{
      codec: 'h264',
      available: true,
      reason: null,
      rateModes: [{ mode: 'quality', available: true, reason: null }],
      hdr: { available: false, reason: 'server_cannot_encode', rateModes: [] },
    }, {
      codec: 'av1',
      available: false,
      reason: 'device_cannot_decode',
      rateModes: [{ mode: 'quality', available: false, reason: 'device_cannot_decode' }],
      hdr: { available: false, reason: 'device_cannot_decode', rateModes: [] },
    }],
    audioTracks: [{
      streamIndex: 0,
      codec: 'aac',
      channels: 2,
      language: 'en',
      title: 'English',
      default: true,
      action: 'copy',
    }],
    subtitleTracks: [],
  } as DownloadChoicesResource
}

function apiFailure(status: number, reason?: string) {
  const config = { headers: new AxiosHeaders() }
  return new AxiosError('Request failed', 'ERR_BAD_REQUEST', config, undefined, {
    data: { error: { code: status, message: 'Request refused', ...(reason ? { details: { reason } } : {}) } },
    status,
    statusText: 'Conflict',
    headers: {},
    config,
  })
}

function createdDownload(): DownloadResource {
  return {
    id: 'DownloadPublicId00001',
    video: VIDEO_ID,
    device: DEVICE_ID,
    state: 'queued',
    stage: null,
    reason: 'slot',
    progressPercent: 0,
    queuePosition: 1,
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
    fileBytes: null,
    sha256: null,
    transferUrl: null,
    createdAt: '2026-12-22T10:00:00Z',
    queuedAt: '2026-12-22T10:00:00Z',
    readyAt: null,
    fetchedAt: null,
    purgeAfter: null,
  } as DownloadResource
}

let createBodies: Record<string, unknown>[]
let createError: AxiosError | null
let presets: DownloadPresetResource[]

function serve() {
  request.mockImplementation(async (url: string, options: { method?: string; body?: string } = {}) => {
    const method = options.method ?? 'GET'
    const body = options.body ? JSON.parse(options.body) as Record<string, unknown> : null
    if (method === 'GET' && url === '/api/devices') {
      return { data: [{ publicId: DEVICE_ID, deviceId: 'test-device-id', name: 'Desktop' }] }
    }
    if (method === 'GET' && url === `/api/devices/${DEVICE_ID}/download-presets`) {
      return { data: presets }
    }
    if (method === 'POST' && url === '/api/downloads/choices') {
      return { data: choicesFixture() }
    }
    if (method === 'POST' && url === '/api/downloads/estimates') {
      return {
        data: {
          id: null,
          state: 'ready',
          estimatedBytes: 2_000_000_000,
          quality: null,
          queuePosition: null,
          progressPercent: 100,
          reason: null,
        },
      }
    }
    if (method === 'POST' && url === '/api/downloads') {
      createBodies.push(body ?? {})
      if (createError) throw createError
      return { data: createdDownload() }
    }
    if (method === 'GET' && url === '/api/downloads') return { data: [] }
    throw new Error(`Unexpected ${method} ${url}`)
  })
}

function Harness() {
  const download = useDownloadItemActions({ videoPublicId: VIDEO_ID, title: 'Fixture Film' })
  return (
    <div>
      {download.downloadActions.map(action => (
        <button key={action.label} type="button" disabled={action.disabled} onClick={action.run}>
          {action.label}
        </button>
      ))}
      {download.downloadDialog}
    </div>
  )
}

function renderHarness() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
  })
  return render(
    <QueryClientProvider client={client}>
      <Harness />
    </QueryClientProvider>,
  )
}

beforeEach(() => {
  window.localStorage.clear()
  createBodies = []
  createError = null
  presets = [{
    id: PRESET_ID,
    device: DEVICE_ID,
    name: 'Cinema',
    isDefault: true,
    choices: {
      resolution: '1080p',
      videoCodec: 'h264',
      rateMode: 'quality',
      rateValue: 3,
      audioLanguages: ['en'],
      subtitleLanguage: null,
      burnInSubtitles: false,
      keepHdr: false,
    },
    createdAt: '2026-12-22T10:00:00Z',
    updatedAt: '2026-12-22T10:00:00Z',
  }]
  request.mockReset()
  serve()
  useAuthStore.setState({
    isAuthenticated: true,
    accessToken: 'token',
    refreshToken: 'refresh',
    user: { publicId: 'MemberPublicId00000001', email: 'member@baander.app', name: 'Member', roles: [] },
  })
  vi.stubGlobal('BaanderElectron', { downloads: makeBridge() })
})

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
  useAuthStore.setState({ isAuthenticated: false, accessToken: null, refreshToken: null, user: null })
})

describe('download item actions', () => {
  it('offers no download actions without the desktop bridge', () => {
    vi.unstubAllGlobals()
    renderHarness()
    expect(screen.queryByRole('button', { name: /Download/ })).not.toBeInTheDocument()
  })

  it('offers Download… and Download with the default preset, sending the preset id', async () => {
    renderHarness()

    expect(await screen.findByRole('button', { name: 'Download…' })).toBeInTheDocument()
    const presetAction = await screen.findByRole('button', { name: 'Download with Cinema' })
    fireEvent.click(presetAction)

    await waitFor(() => expect(createBodies).toHaveLength(1))
    expect(createBodies[0]).toMatchObject({
      video: VIDEO_ID,
      deviceId: DEVICE_ID,
      presetId: PRESET_ID,
    })
    expect(createBodies[0]).not.toHaveProperty('selection')
  })

  it('opens the dialog with reasons when a preset start answers 409', async () => {
    createError = apiFailure(409, 'device_cannot_decode')
    renderHarness()

    fireEvent.click(await screen.findByRole('button', { name: 'Download with Cinema' }))

    const dialog = await screen.findByRole('dialog', { name: 'Download Fixture Film' })
    expect(dialog).toBeVisible()
    expect(await screen.findByText('this device cannot play AV1')).toBeInTheDocument()
    expect(screen.getAllByText(/cannot play/i).length).toBeGreaterThan(0)
  })
})
