import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, fireEvent, screen, waitFor } from '@testing-library/react'
import { AxiosError, AxiosHeaders } from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../tests/test-utils'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import type {
  DownloadChoicesResource,
  DownloadEstimateResource,
  DownloadPresetResource,
  DownloadResource,
} from '@/shared/api-client/gen/endpoints'
import { DownloadDialog } from '../components/DownloadDialog'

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
  const list = vi.fn(async () => ({
    folder: '/home/test/Videos/Baander',
    downloads: [],
    folderTotalBytes: 0,
    freeBytes: 10 * 1024 ** 3,
  }))
  const entry = {
    downloadId: 'DownloadPublicId00001',
    videoPublicId: VIDEO_ID,
    title: 'Fixture Film',
    fileName: 'Fixture Film.mp4',
    folder: '/home/test/Videos/Baander',
    path: '/home/test/Videos/Baander/Fixture Film.mp4',
    url: '/api/downloads/DownloadPublicId00001/file?chain=c&token=t',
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
    list,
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
    original: { available: true, reason: null },
    resolutions: [
      { id: 'source', width: 3840, height: 2160, available: true, reason: null },
      { id: '720p', width: 1280, height: 720, available: true, reason: null },
      { id: '1080p', width: 1920, height: 1080, available: true, reason: null },
      { id: '4K', width: 3840, height: 2160, available: false, reason: 'quality_policy' },
    ],
    codecs: [
      {
        codec: 'h264',
        available: true,
        reason: null,
        rateModes: [
          { mode: 'quality', available: true, reason: null },
          { mode: 'bitrate', available: true, reason: null },
          { mode: 'size', available: true, reason: null },
        ],
        hdr: {
          available: false,
          reason: 'server_cannot_encode',
          rateModes: [
            { mode: 'quality', available: false, reason: 'server_cannot_encode' },
            { mode: 'bitrate', available: false, reason: 'server_cannot_encode' },
            { mode: 'size', available: false, reason: 'server_cannot_encode' },
          ],
        },
      },
      {
        codec: 'hevc',
        available: true,
        reason: null,
        rateModes: [
          { mode: 'quality', available: true, reason: null },
          { mode: 'bitrate', available: true, reason: null },
          { mode: 'size', available: true, reason: null },
        ],
        hdr: {
          available: true,
          reason: null,
          rateModes: [
            { mode: 'quality', available: true, reason: null },
            { mode: 'bitrate', available: true, reason: null },
            { mode: 'size', available: true, reason: null },
          ],
        },
      },
      {
        codec: 'av1',
        available: false,
        reason: 'device_cannot_decode',
        rateModes: [
          { mode: 'quality', available: false, reason: 'device_cannot_decode' },
          { mode: 'bitrate', available: false, reason: 'device_cannot_decode' },
          { mode: 'size', available: false, reason: 'device_cannot_decode' },
        ],
        hdr: {
          available: false,
          reason: 'device_cannot_decode',
          rateModes: [
            { mode: 'quality', available: false, reason: 'device_cannot_decode' },
            { mode: 'bitrate', available: false, reason: 'device_cannot_decode' },
            { mode: 'size', available: false, reason: 'device_cannot_decode' },
          ],
        },
      },
    ],
    audioTracks: [{
      streamIndex: 0,
      codec: 'aac',
      channels: 6,
      language: 'en',
      title: 'English',
      default: true,
      action: 'copy',
    }],
    subtitleTracks: [{
      key: 's0',
      codec: 'subrip',
      language: 'en',
      title: 'English',
      default: true,
      forced: false,
      sdh: false,
      delivery: 'soft',
      reason: null,
    }],
  } as DownloadChoicesResource
}

function estimateFixture(overrides: Partial<DownloadEstimateResource>): DownloadEstimateResource {
  return {
    id: null,
    state: 'ready',
    estimatedBytes: 4_000_000_000,
    quality: {
      model: 'vmaf_v1.0.16_3d0h',
      meanScore: 91.5,
      lowScore: 84.2,
      samples: 8,
      basis: 'sdr',
    },
    queuePosition: null,
    progressPercent: 100,
    reason: null,
    ...overrides,
  } as DownloadEstimateResource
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
  }
}

function apiFailure(status: number, reason?: string) {
  const config = { headers: new AxiosHeaders() }
  return new AxiosError('Request failed', 'ERR_BAD_REQUEST', config, undefined, {
    data: {
      error: {
        code: status,
        message: 'Request refused',
        ...(reason ? { details: { reason } } : {}),
      },
    },
    status,
    statusText: 'Conflict',
    headers: {},
    config,
  })
}

interface ServerState {
  choices: DownloadChoicesResource
  estimates: DownloadEstimateResource[]
  presets: DownloadPresetResource[]
  presetConflict: boolean
  createError: AxiosError | null
  createBodies: Record<string, unknown>[]
  presetBodies: Record<string, unknown>[]
  estimateBodies: Record<string, unknown>[]
}

let state: ServerState

function serve() {
  request.mockImplementation(async (url: string, options: { method?: string; body?: string } = {}) => {
    const method = options.method ?? 'GET'
    const body = options.body ? JSON.parse(options.body) as Record<string, unknown> : null
    if (method === 'GET' && url === '/api/devices') {
      return { data: [{ publicId: DEVICE_ID, deviceId: 'test-device-id', name: 'Desktop' }] }
    }
    if (method === 'GET' && url === `/api/devices/${DEVICE_ID}/download-presets`) {
      return { data: state.presets }
    }
    if (method === 'POST' && url === `/api/devices/${DEVICE_ID}/download-presets`) {
      if (state.presetConflict) throw apiFailure(409, 'name_taken')
      state.presetBodies.push(body ?? {})
      const preset = {
        id: PRESET_ID,
        device: DEVICE_ID,
        name: String(body?.name ?? 'Preset'),
        isDefault: body?.isDefault === true,
        choices: body?.choices,
        createdAt: '2026-12-22T10:00:00Z',
        updatedAt: '2026-12-22T10:00:00Z',
      } as DownloadPresetResource
      state.presets = [...state.presets, preset]
      return { data: preset }
    }
    if (method === 'POST' && url === '/api/downloads/choices') {
      return { data: state.choices }
    }
    if (method === 'POST' && url === '/api/downloads/estimates') {
      state.estimateBodies.push(body ?? {})
      const next = state.estimates.length > 1 ? state.estimates.shift()! : state.estimates[0]
      return { data: next }
    }
    if (method === 'GET' && url.startsWith('/api/downloads/estimates/')) {
      const next = state.estimates.length > 1 ? state.estimates.shift()! : state.estimates[0]
      return { data: next }
    }
    if (method === 'POST' && url === '/api/downloads') {
      state.createBodies.push(body ?? {})
      if (state.createError) throw state.createError
      return { data: createdDownload() }
    }
    if (method === 'GET' && url === '/api/downloads') return { data: [] }
    throw new Error(`Unexpected ${method} ${url}`)
  })
}

beforeEach(() => {
  window.localStorage.clear()
  state = {
    choices: choicesFixture(),
    estimates: [estimateFixture({})],
    presets: [],
    presetConflict: false,
    createError: null,
    createBodies: [],
    presetBodies: [],
    estimateBodies: [],
  }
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

function renderDialog() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
  })
  return render(
    <QueryClientProvider client={client}>
      <DownloadDialog
        open
        onOpenChange={vi.fn()}
        videoPublicId={VIDEO_ID}
        title="Fixture Film"
      />
    </QueryClientProvider>,
  )
}

describe('DownloadDialog', () => {
  it('renders no controls in a browser without the desktop bridge', () => {
    vi.unstubAllGlobals()
    const view = renderDialog()
    expect(view.container).toBeEmptyDOMElement()
    expect(request).not.toHaveBeenCalled()
  })

  it('shows AV1 disabled with the device decode reason', async () => {
    renderDialog()

    await screen.findByText('Download Fixture Film')
    const av1 = await screen.findByRole('button', { name: 'AV1' })
    expect(av1).toBeDisabled()
    expect(screen.getByText('this device cannot play AV1')).toBeInTheDocument()
  })

  it('shows the measured quality estimate size and score, and enables Start', async () => {
    renderDialog()

    expect(await screen.findByText('Estimated size: 3.7 GB')).toBeInTheDocument()
    expect(screen.getByText(/Quality score: 91\.5/)).toBeInTheDocument()
    await waitFor(() => expect(screen.getByRole('button', { name: 'Start' })).toBeEnabled())
    expect(state.estimateBodies[0]).toMatchObject({ video: VIDEO_ID })
    expect(state.estimateBodies[0]?.selection).toMatchObject({ rateMode: 'quality', resolution: '1080p', videoCodec: 'h264' })
  })

  it('walks through waiting, measuring and measured estimate states, keeping Start disabled until measured', async () => {
    state.estimates = [
      estimateFixture({ id: 'EstimatePublicId00001', state: 'queued', estimatedBytes: null, quality: null, queuePosition: 2, progressPercent: 0 }),
      estimateFixture({ id: 'EstimatePublicId00001', state: 'running', estimatedBytes: null, quality: null, progressPercent: 40 }),
      estimateFixture({}),
    ]
    renderDialog()

    expect(await screen.findByText(/Waiting for a slot/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Start' })).toBeDisabled()
    expect(await screen.findByText(/Measuring sample encodes/, {}, { timeout: 3000 })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Start' })).toBeDisabled()
    expect(await screen.findByText(/Estimated size: 3\.7 GB/, {}, { timeout: 3000 })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Start' })).toBeEnabled()
  })

  it('shows a failed estimate and retries it', async () => {
    state.estimates = [
      estimateFixture({ state: 'failed', estimatedBytes: null, quality: null, reason: 'encode_failed' }),
      estimateFixture({}),
    ]
    renderDialog()

    expect(await screen.findByText(/Estimate failed/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Start' })).toBeDisabled()
    fireEvent.click(screen.getByRole('button', { name: 'Retry' }))

    expect(await screen.findByText('Estimated size: 3.7 GB')).toBeInTheDocument()
    expect(state.estimateBodies).toHaveLength(2)
    expect(screen.getByRole('button', { name: 'Start' })).toBeEnabled()
  })

  it('saves a preset and starts from that preset id', async () => {
    state.estimates = [
      estimateFixture({ id: 'EstimatePublicId00001', state: 'queued', estimatedBytes: null, quality: null, queuePosition: 1, progressPercent: 0 }),
    ]
    renderDialog()

    await screen.findByRole('button', { name: 'AV1' })
    fireEvent.change(screen.getByLabelText('Preset name'), { target: { value: 'Cinema' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save preset' }))

    await waitFor(() => expect(state.presetBodies).toHaveLength(1))
    expect(state.presetBodies[0]).toMatchObject({
      name: 'Cinema',
      choices: { resolution: '1080p', videoCodec: 'h264', rateMode: 'quality', rateValue: 3 },
    })
    await waitFor(() => expect(screen.getByRole('button', { name: 'Start' })).toBeEnabled())
    fireEvent.click(screen.getByRole('button', { name: 'Start' }))

    await waitFor(() => expect(state.createBodies).toHaveLength(1))
    expect(state.createBodies[0]).toMatchObject({
      video: VIDEO_ID,
      deviceId: DEVICE_ID,
      presetId: PRESET_ID,
    })
    expect(state.createBodies[0]).not.toHaveProperty('selection')
  })

  it('shows an inline name conflict when the preset name is taken', async () => {
    state.presetConflict = true
    renderDialog()

    await screen.findByRole('button', { name: 'AV1' })
    fireEvent.change(screen.getByLabelText('Preset name'), { target: { value: 'Cinema' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save preset' }))

    expect(await screen.findByRole('alert')).toHaveTextContent(/already exists/i)
  })

  it('warns when the estimate exceeds the bridge free space', async () => {
    const bridge = makeBridge()
    bridge.list.mockResolvedValue({
      folder: '/home/test/Videos/Baander',
      downloads: [],
      folderTotalBytes: 0,
      freeBytes: 1_000_000_000,
    })
    vi.stubGlobal('BaanderElectron', { downloads: bridge })
    renderDialog()

    expect(await screen.findByText(/free space/i)).toBeInTheDocument()
  })
})
