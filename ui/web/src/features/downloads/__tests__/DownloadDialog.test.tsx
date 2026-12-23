import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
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
import { DEVICE_ID, MEMBER, VIDEO_ID, desktopBridge, serverRow } from './download-fixtures'

const { request } = vi.hoisted(() => ({ request: vi.fn() }))

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
  customInstance: request,
  blobInstance: vi.fn(),
}))

const PRESET_ID = 'PresetPublicId0000001'

type SubtitleTrack = DownloadChoicesResource['subtitleTracks'][number]

function subtitle(key: string, language: string, title: string, overrides: Partial<SubtitleTrack> = {}): SubtitleTrack {
  return {
    key,
    language,
    title,
    codec: 'subrip',
    default: false,
    forced: false,
    sdh: false,
    delivery: 'soft',
    reason: null,
    ...overrides,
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
    subtitleTracks: [
      subtitle('s0', 'da', 'Dansk'),
      subtitle('s1', 'en', 'English', { default: true }),
      subtitle('s2', 'en', 'Signs', { forced: true }),
      subtitle('p0', 'en', 'Blu-ray', { delivery: 'burn_in', reason: 'image_subtitle' }),
    ],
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
  return serverRow({ state: 'queued', reason: 'slot', queuePosition: 1, transferUrl: null, sha256: null })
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
  estimateError: AxiosError | null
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
      if (state.estimateError) throw state.estimateError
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
    estimateError: null,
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
    user: MEMBER,
  })
  vi.stubGlobal('BaanderElectron', { downloads: desktopBridge() })
  // The select's list needs both, and jsdom has neither.
  Object.defineProperty(HTMLElement.prototype, 'scrollIntoView', { configurable: true, value: vi.fn() })
  Object.defineProperty(HTMLElement.prototype, 'hasPointerCapture', { configurable: true, value: () => false })
})

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
  Reflect.deleteProperty(HTMLElement.prototype, 'scrollIntoView')
  Reflect.deleteProperty(HTMLElement.prototype, 'hasPointerCapture')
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

async function choose(select: string, option: RegExp) {
  fireEvent.keyDown(await screen.findByRole('combobox', { name: select }), { key: 'ArrowDown' })
  fireEvent.click(await screen.findByRole('option', { name: option }))
}

async function start(): Promise<Record<string, unknown>> {
  await waitFor(() => expect(screen.getByRole('button', { name: 'Start' })).toBeEnabled())
  fireEvent.click(screen.getByRole('button', { name: 'Start' }))
  await waitFor(() => expect(state.createBodies.length).toBeGreaterThan(0))
  return state.createBodies.at(-1)?.selection as Record<string, unknown>
}

function savedPreset(choices: Partial<DownloadPresetResource['choices']>): DownloadPresetResource {
  return {
    id: PRESET_ID,
    device: DEVICE_ID,
    name: 'Cinema',
    isDefault: false,
    choices: {
      resolution: '1080p',
      videoCodec: 'hevc',
      rateMode: 'quality',
      rateValue: 4,
      audioLanguages: ['en'],
      subtitleLanguage: null,
      burnInSubtitles: false,
      keepHdr: false,
      ...choices,
    },
    createdAt: '2026-12-22T10:00:00Z',
    updatedAt: '2026-12-22T10:00:00Z',
  }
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

  it('carries the chosen text tracks, the default one first, and burns one track of any kind in', async () => {
    renderDialog()

    fireEvent.click(await screen.findByRole('checkbox', { name: 'Subtitles da · Dansk' }))
    fireEvent.click(screen.getByRole('checkbox', { name: 'Subtitles en · English' }))
    await choose('Burned-in subtitles', /Blu-ray/)

    expect(await start()).toMatchObject({ subtitles: ['s1', 's0'], burnInSubtitle: 'p0' })
    expect(state.estimateBodies).toHaveLength(1)
  })

  it('offers an image track only to be burned in, and says why', async () => {
    renderDialog()

    const carried = await screen.findByRole('group', { name: 'Subtitle tracks' })
    expect(within(carried).getAllByRole('checkbox').map(box => box.getAttribute('aria-label')))
      .toEqual(['Subtitles da · Dansk', 'Subtitles en · English', 'Subtitles en · Signs · forced'])
    expect(screen.getByText('en · Blu-ray: Image subtitles can only be burned in')).toBeInTheDocument()
  })

  it('has a track in the file or in the picture, not both', async () => {
    renderDialog()
    const english = await screen.findByRole('checkbox', { name: 'Subtitles en · English' })
    fireEvent.click(english)
    await choose('Burned-in subtitles', /English/)
    expect(english).not.toBeChecked()

    fireEvent.click(english)
    expect(await start()).toMatchObject({ subtitles: ['s1'], burnInSubtitle: null })
  })

  it('takes no subtitle choice for the original file', async () => {
    renderDialog()
    fireEvent.click(await screen.findByRole('checkbox', { name: 'Subtitles en · English' }))
    fireEvent.click(screen.getByRole('checkbox', { name: 'Original (source file)' }))

    expect(screen.getByRole('checkbox', { name: 'Subtitles en · English' })).toBeDisabled()
    expect(screen.getByRole('combobox', { name: 'Burned-in subtitles' })).toBeDisabled()
    expect(await start()).toEqual({ original: true })
  })

  it('needs an audio track of a video that has some', async () => {
    renderDialog()
    const track = await screen.findByRole('checkbox', { name: 'Audio track 1' })
    await waitFor(() => expect(screen.getByRole('button', { name: 'Start' })).toBeEnabled())

    fireEvent.click(track)
    await waitFor(() => expect(state.estimateBodies).toHaveLength(2))
    expect(await screen.findByText('Estimated size: 3.7 GB')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Start' })).toBeDisabled()
  })

  it('converts a video without audio', async () => {
    state.choices = { ...choicesFixture(), audioTracks: [] }
    renderDialog()

    expect(await screen.findByText('No audio tracks are listed.')).toBeInTheDocument()
    expect(await start()).toMatchObject({ audioStreams: [] })
  })

  it.each([['Average bitrate', '1000', '1001', 1_000_000_000], ['Target size', '1024', '1025', 1024 ** 4]])(
    'sends no more than the server takes as %s',
    async (mode, largest, tooMuch, rateValue) => {
      renderDialog()
      fireEvent.click(await screen.findByRole('button', { name: mode }))
      const input = screen.getByRole('spinbutton', { name: new RegExp(mode) })

      fireEvent.change(input, { target: { value: tooMuch } })
      expect(screen.getByRole('button', { name: 'Start' })).toBeDisabled()
      expect(screen.getByRole('alert')).toHaveTextContent(`up to ${largest}`)

      fireEvent.change(input, { target: { value: largest } })
      expect(await start()).toMatchObject({ rateValue })
      expect(state.estimateBodies.map(body => (body.selection as { rateValue: number }).rateValue))
        .not.toContain(Number(tooMuch) * (rateValue / Number(largest)))
    },
  )

  it('says that a rate leaves no room for the video, for the estimate and for the start', async () => {
    state.estimateError = apiFailure(422, 'rate_too_low')
    state.createError = apiFailure(422, 'rate_too_low')
    renderDialog()
    fireEvent.click(await screen.findByRole('button', { name: 'Target size' }))

    expect(await screen.findByText(/Estimate failed: The target size or bitrate leaves no room/)).toBeInTheDocument()
    await start()
    expect(await screen.findByText('The target size or bitrate leaves no room for the video beside its audio')).toBeInTheDocument()
  })

  it('saves a preset with its languages and starts with the dialog’s exact choices', async () => {
    renderDialog()
    await choose('Burned-in subtitles', /Dansk/)
    fireEvent.change(screen.getByLabelText('Preset name'), { target: { value: 'Cinema' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save preset' }))

    await waitFor(() => expect(state.presetBodies).toHaveLength(1))
    expect(state.presetBodies[0]).toMatchObject({
      name: 'Cinema',
      choices: {
        resolution: '1080p',
        videoCodec: 'h264',
        rateMode: 'quality',
        rateValue: 3,
        audioLanguages: ['en'],
        subtitleLanguage: 'da',
        burnInSubtitles: true,
      },
    })
    expect(await start()).toMatchObject({ resolution: '1080p', audioStreams: [0], subtitles: [], burnInSubtitle: 's0' })
    expect(state.createBodies[0]).toMatchObject({ video: VIDEO_ID, deviceId: DEVICE_ID })
    expect(state.createBodies[0]).not.toHaveProperty('presetId')
  })

  it('shows what a preset takes of this video and starts with it before the size is measured', async () => {
    state.presets = [savedPreset({ resolution: '4K', subtitleLanguage: 'eng', keepHdr: true })]
    state.choices = choicesFixture()
    state.choices.resolutions = state.choices.resolutions.map(item => (item.id === '4K'
      ? { ...item, available: false, reason: 'user_cap' as const }
      : item))
    state.estimates = [
      estimateFixture({ id: 'EstimatePublicId00001', state: 'queued', estimatedBytes: null, quality: null, queuePosition: 1, progressPercent: 0 }),
    ]
    renderDialog()
    fireEvent.click(await screen.findByRole('button', { name: 'Use preset Cinema' }))

    expect(screen.getByRole('combobox', { name: 'Resolution' })).toHaveTextContent('1080p')
    expect(screen.getByRole('checkbox', { name: 'Subtitles en · English' })).toBeChecked()
    expect(screen.getByRole('checkbox', { name: 'Keep HDR' })).toBeChecked()
    expect(await start()).toEqual({
      original: false,
      resolution: '1080p',
      videoCodec: 'hevc',
      rateMode: 'quality',
      rateValue: 4,
      audioStreams: [0],
      subtitles: ['s1'],
      burnInSubtitle: null,
      keepHdr: true,
    })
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
    const bridge = desktopBridge()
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
