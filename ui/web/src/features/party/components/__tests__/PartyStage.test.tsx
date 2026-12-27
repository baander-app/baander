import { act, cleanup, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { ReactNode } from 'react'
import { createMemoryRouter, RouterProvider, useParams, useRoutes } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { MoviePlayerOverlay } from '@/features/catalog/components/MoviePlayerOverlay'
import { VideoPlaybackRuntime } from '@/features/catalog/components/VideoPlaybackRuntime'
import { useVideoPresentation } from '@/features/catalog/stores/video-presentation-store'
import { ContextPanel } from '@/features/layout/components/ContextPanel'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { createShortcutDefinitions, type ShortcutDependencies } from '@/shared/lib/shortcut-definitions'
import { render } from '../../../../../tests/test-utils'
import { partyVideoOutput } from '../../services/party-media-outputs'
import {
  registerPartyPlaybackController,
  type PartyPlaybackController,
} from '../../services/party-playback-controller'
import { usePartyPlaybackStore } from '../../stores/party-playback-store'
import { usePartyStore } from '../../stores/party-store'
import { usePartyViewStore } from '../../stores/party-view-store'
import { PartySheet } from '../PartySheet'
import { PartyStage } from '../PartyStage'
import { BEN_ID, PARTY_ID, playingParty, setWindowWidth, signIn } from './party-panel-harness'

const PARTY_VIDEO = 'videoArrival000000001'

const { execution, player, information, intents, session } = vi.hoisted(() => ({
  execution: {
    localRecovery: {
      eligible: false,
      fence: () => null,
      rearmAfterRegistration: () => undefined,
    },
    ready: vi.fn(),
    prepare: vi.fn(async () => undefined),
    execute: vi.fn(async () => ({ observedState: 'paused', position: 0 })),
    quiesce: vi.fn(async () => ({ observedState: 'paused', position: 0 })),
    release: vi.fn(async () => ({ observedState: 'stopped', position: 0 })),
    observe: vi.fn(() => ({ observedState: 'paused', position: 0 })),
  },
  /** Every video element the fake player mounted, in order. */
  player: { videos: [] as HTMLVideoElement[] },
  /** The arguments of every playback information read. */
  information: { reads: [] as Array<[string, string | undefined]> },
  intents: vi.fn(async () => undefined),
  session: {
    snapshot: {
      activeIncarnationId: 'local',
      activeDestinationId: 'destination',
      transfer: null,
      media: { kind: 'video', publicId: 'videoPersonal00000001' },
      position: 0,
      destinations: [],
      desiredState: 'paused',
      observedState: 'paused',
    } as Record<string, unknown> | undefined,
    endpoint: { incarnationId: 'local' } as { incarnationId: string } | null,
    connected: true,
  },
}))

vi.mock('@/shared/api-client/axios-instance', async importOriginal => {
  const { fakeServer: server } = await import('./party-panel-harness')
  return {
    ...await importOriginal<typeof import('@/shared/api-client/axios-instance')>(),
    AXIOS_INSTANCE: { get: vi.fn(), put: vi.fn(), post: vi.fn() },
    customInstance: (url: string, options: { method?: string; body?: unknown }) => server.handle(url, options),
  }
})
vi.mock('@/shared/api-client/gen/endpoints', async importOriginal => ({
  ...await importOriginal<typeof import('@/shared/api-client/gen/endpoints')>(),
  useGetPartySessionIndex: () => ({ data: false }),
  useTvEpisodeShow: () => ({ data: undefined }),
}))
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))
vi.mock('@/features/auth/stores/auth-store', async () => {
  const { create } = await import('zustand')
  return {
    useAuthStore: create<{ user: { publicId: string } | null; principalSessionId: string | null }>()(() => ({
      user: null,
      principalSessionId: null,
    })),
  }
})
vi.mock('@/features/party/components/PartyInviteButton', () => ({ PartyInviteButton: () => null }))
vi.mock('@/features/layout/components/QueueTab', () => ({ QueueTab: () => <p>Play queue</p> }))
vi.mock('@/features/layout/components/LyricsTab', () => ({ LyricsTab: () => <p>Song lyrics</p> }))
vi.mock('@/features/layout/components/DetailsTab', () => ({ DetailsTab: () => <p>Track details</p> }))
vi.mock('@/features/layout/components/PlayerBar', () => ({ PlayerBar: () => null }))
vi.mock('@/features/session/components/PlaybackDestinationSelector', () => ({
  PlaybackDestinationSelector: () => null,
}))
vi.mock('@/features/settings/hooks/use-user-settings', () => ({
  useUserSetting: () => ({ data: { value: false }, isError: false, isPending: false }),
}))
vi.mock('@/features/catalog/hooks/use-video-intro-segments', async importOriginal => ({
  ...await importOriginal<typeof import('@/features/catalog/hooks/use-video-intro-segments')>(),
  useVideoIntroSegments: () => ({ data: undefined }),
}))
vi.mock('@/features/catalog/hooks/use-episode-successor', async importOriginal => ({
  ...await importOriginal<typeof import('@/features/catalog/hooks/use-episode-successor')>(),
  useEpisodeSuccessor: () => ({ data: undefined }),
}))
vi.mock('@/features/catalog/hooks/use-video-viewing-reporter', () => ({
  useVideoViewingReporter: () => ({ tick: vi.fn(), action: vi.fn(), flush: vi.fn(async () => undefined) }),
}))
vi.mock('@/features/catalog/hooks/use-video-playback-information', () => ({
  useVideoPlaybackInformation: (videoId: string, party?: string) => {
    information.reads.push([videoId, party])
    return {
      data: {
        qualityChoices: [],
        audioTracks: [],
        subtitleTracks: [],
        chapters: [{ start: 0, end: 600, title: 'Arrival at the shell' }],
        preview: { state: 'unavailable', url: null, interval: 10, width: 160, height: 90, columns: 10, count: 0 },
      },
      previewUrl: null,
      isPending: false,
      isError: false,
      refetch: vi.fn(),
    }
  },
}))
vi.mock('@/features/session/hooks/use-playback-session', () => ({
  usePlaybackSession: () => session,
}))
vi.mock('@/features/session/services/playback-execution', async importOriginal => ({
  ...await importOriginal<typeof import('@/features/session/services/playback-execution')>(),
  requestPlayback: intents,
}))
// The player mounts one video element into the host for each video it opens, as the real one does.
vi.mock('@/features/catalog/hooks/useBaanderPlayer', async () => {
  const { useEffect } = await import('react')
  return {
    useBaanderPlayer: (options: { videoId: string; containerRef: { current: HTMLDivElement } }) => {
      useEffect(() => {
        if (options.videoId === '') {
          return undefined
        }
        const video = document.createElement('video')
        video.dataset.videoId = options.videoId
        player.videos.push(video)
        options.containerRef.current.appendChild(video)
        return () => video.remove()
      }, [options.videoId, options.containerRef])
      return {
        execution,
        presentationCommands: null,
        selectSubtitle: vi.fn(async () => undefined),
        duration: 6960,
        currentTime: 130,
        pendingSeekPosition: null,
        state: 'playing',
        error: null,
        settings: null,
      }
    },
  }
})

/** Stands in for the party playback controller: stepping out and back moves the mode as the real one does. */
const controller = {
  stepOut: vi.fn(() => usePartyPlaybackStore.getState().setMode('stepped-out')),
  backToParty: vi.fn(() => usePartyPlaybackStore.getState().setMode('following')),
  playHere: vi.fn(() => true),
  resumeFromGesture: vi.fn(),
}

function AlbumPage() {
  const { publicId } = useParams()
  return <p>Album {publicId}</p>
}

/** The two pages these tests move between: the party route with its stage, and an album page. */
function Pages() {
  return useRoutes([
    { path: '/party/:publicId', element: <PartyStage publicId={PARTY_ID} /> },
    { path: '/music/albums/:publicId', element: <AlbumPage /> },
  ])
}

function joinParty() {
  signIn(BEN_ID)
  act(() => {
    usePartyStore.getState().follow(PARTY_ID)
    usePartyStore.getState().applyState(playingParty())
    usePartyStore.getState().setConnected(true)
    usePartyPlaybackStore.getState().setMode('following')
  })
}

function renderApp(extra: ReactNode = null) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  const router = createMemoryRouter([
    {
      path: '*',
      element: (
        <>
          <VideoPlaybackRuntime />
          <main>
            <Pages />
          </main>
          <ContextPanel />
          <PartySheet />
          {extra}
        </>
      ),
    },
  ], { initialEntries: [`/party/${PARTY_ID}`] })
  render(
    <QueryClientProvider client={client}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  )
  return router
}

async function loadPartyVideo() {
  const output = partyVideoOutput()
  expect(output).not.toBeNull()
  await act(async () => {
    await output!.load(PARTY_VIDEO, PARTY_ID, 130, new AbortController().signal)
  })
}

function stage() {
  return screen.getByRole('region', { name: 'Party video' })
}

function picture() {
  return screen.queryByRole('region', { name: 'Small party video' })
}

function theVideo() {
  const video = player.videos.find(element => element.dataset.videoId === PARTY_VIDEO)
  expect(video).toBeDefined()
  return video!
}

let unregister: () => void = () => undefined
let load: ReturnType<typeof vi.spyOn>

beforeEach(() => {
  setWindowWidth(1280)
  useContextPanelStore.setState(useContextPanelStore.getInitialState(), true)
  useContextPanelStore.setState({ isOpen: true, mode: 'expanded', showsParty: true })
  player.videos = []
  information.reads = []
  unregister = registerPartyPlaybackController(controller as unknown as PartyPlaybackController)
  load = vi.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(() => undefined)
  Object.defineProperty(document.documentElement, 'requestFullscreen', {
    configurable: true,
    value: vi.fn(async () => undefined),
  })
})

afterEach(() => {
  cleanup()
  unregister()
  load.mockRestore()
  vi.clearAllMocks()
  Reflect.deleteProperty(document.documentElement, 'requestFullscreen')
  usePartyStore.getState().reset()
  usePartyPlaybackStore.getState().reset()
  usePartyViewStore.getState().reset()
  useAuthStore.setState({ user: null })
})

describe('the watch-party stage', () => {
  it('moves the video into the panel picture without a reload when the member opens an album, and back to the stage on the party route', async () => {
    joinParty()
    const router = renderApp()
    await loadPartyVideo()

    const video = theVideo()
    expect(within(stage()).getByTestId('party-stage-video')).toContainElement(video)
    expect(picture()).not.toBeInTheDocument()

    await act(async () => {
      await router.navigate('/music/albums/albumArrival000000001')
    })

    expect(screen.queryByRole('region', { name: 'Party video' })).not.toBeInTheDocument()
    expect(picture()).toContainElement(video)
    expect(player.videos).toHaveLength(1)
    expect(execution.prepare).toHaveBeenCalledTimes(1)
    expect(load).not.toHaveBeenCalled()

    await act(async () => {
      await router.navigate(`/party/${PARTY_ID}`)
    })

    expect(within(stage()).getByTestId('party-stage-video')).toContainElement(video)
    expect(picture()).not.toBeInTheDocument()
    expect(player.videos).toHaveLength(1)
    expect(execution.prepare).toHaveBeenCalledTimes(1)
    expect(load).not.toHaveBeenCalled()
  })

  it('steps the member out when they close the stage, and Back to the party restores it', async () => {
    joinParty()
    renderApp()
    await loadPartyVideo()
    const video = theVideo()

    await userEvent.click(within(stage()).getByRole('button', { name: 'Close the video' }))

    expect(controller.stepOut).toHaveBeenCalledTimes(1)
    expect(within(stage()).getByText('You stepped out of the party.')).toBeInTheDocument()
    expect(video).not.toBeVisible()

    await userEvent.click(within(stage()).getByRole('button', { name: 'Back to the party' }))

    expect(controller.backToParty).toHaveBeenCalledTimes(1)
    expect(within(stage()).getByTestId('party-stage-video')).toContainElement(video)
    expect(video).toBeVisible()
    expect(within(stage()).queryByText('You stepped out of the party.')).not.toBeInTheDocument()
  })

  it('keeps the video visible to a member who stepped out by pausing', async () => {
    joinParty()
    renderApp()
    await loadPartyVideo()

    act(() => {
      usePartyPlaybackStore.getState().setMode('stepped-out')
    })

    expect(theVideo()).toBeVisible()
    expect(within(stage()).getByRole('button', { name: 'Back to the party' })).toBeInTheDocument()
  })

  it('steers through the party route and reads the playback information with the party named', async () => {
    joinParty()
    renderApp()
    await loadPartyVideo()

    await userEvent.click(within(stage()).getByRole('button', { name: 'Pause' }))

    expect(intents).toHaveBeenCalledWith({ action: 'pause' })
    expect(information.reads).toContainEqual([PARTY_VIDEO, PARTY_ID])
    expect(within(stage()).getByText('Arrival at the shell')).toBeInTheDocument()
  })

  it('offers Play here while the party plays on none of the member devices', async () => {
    joinParty()
    act(() => {
      usePartyPlaybackStore.getState().setMode('standby')
    })
    renderApp()

    expect(within(stage()).getByText('The party is not playing on any of your devices.')).toBeInTheDocument()
    await userEvent.click(within(stage()).getByRole('button', { name: 'Play here' }))

    expect(controller.playHere).toHaveBeenCalledTimes(1)
  })

  it('opens the party panel over the full-screen video from the chip on the video controls', async () => {
    act(() => {
      useContextPanelStore.setState({ showsParty: false })
    })
    joinParty()
    renderApp()
    await loadPartyVideo()
    const video = theVideo()

    await userEvent.click(within(stage()).getByRole('button', { name: 'Full screen' }))

    expect(document.documentElement.requestFullscreen).toHaveBeenCalled()
    const fullScreen = screen.getByRole('dialog', { name: 'Arrival' })
    expect(within(fullScreen).getByTestId('party-stage-video')).toContainElement(video)
    const settings = createShortcutDefinitions({} as ShortcutDependencies).find(({ id }) => id === 'navigation.settings')
    expect(settings?.enabled?.()).toBe(false)

    await userEvent.click(within(fullScreen).getByRole('button', { name: 'Open the party, 2 members' }))

    const panel = within(fullScreen).getByRole('complementary', { name: 'Party' })
    expect(within(panel).getByText('Watch party')).toBeInTheDocument()
    expect(within(fullScreen).getByTestId('party-stage-video')).toContainElement(video)
    expect(picture()).not.toBeInTheDocument()
  })

  it('fills the window when the browser refuses full screen, and says so without disturbing the video', async () => {
    vi.mocked(document.documentElement.requestFullscreen).mockRejectedValueOnce(new TypeError('Permissions check failed'))
    joinParty()
    renderApp()
    await loadPartyVideo()
    const video = theVideo()

    await userEvent.click(within(stage()).getByRole('button', { name: 'Full screen' }))

    const fullScreen = screen.getByRole('dialog', { name: 'Arrival' })
    expect(within(fullScreen).getByTestId('party-stage-video')).toContainElement(video)
    expect(await within(fullScreen).findByText('Full screen is not available in this browser, so the video fills the window.')).toBeInTheDocument()
    expect(screen.queryByText('Permissions check failed')).not.toBeInTheDocument()
    expect(useVideoPresentation.getState().error).toBeNull()

    await userEvent.click(within(fullScreen).getByRole('button', { name: 'Exit full screen' }))

    expect(within(stage()).getByTestId('party-stage-video')).toContainElement(video)
    expect(screen.queryByText('Full screen is not available in this browser, so the video fills the window.')).not.toBeInTheDocument()
  })

  it('shows the stage and the sheet together at phone width, with the sheet at its peek and the video on the stage', async () => {
    setWindowWidth(390)
    act(() => {
      useContextPanelStore.setState({ isOpen: false, showsParty: false })
    })
    joinParty()
    renderApp()
    await loadPartyVideo()
    const video = theVideo()

    await userEvent.click(within(stage()).getByRole('button', { name: 'Open the party, 2 members' }))

    const sheet = screen.getByRole('dialog', { name: 'Party' })
    expect(sheet).toHaveAttribute('data-peek', 'true')
    expect(within(sheet).getByText('Watch party')).toBeInTheDocument()
    // A modal sheet would hide the rest of the page from assistive technology; the peek leaves the stage in reach.
    expect(within(stage()).getByTestId('party-stage-video')).toContainElement(video)
    expect(video).toBeVisible()
    expect(within(sheet).queryByRole('region', { name: 'Small party video' })).not.toBeInTheDocument()
  })
})

describe('the cinema overlay beside the party', () => {
  it('still takes the host for personal playback', async () => {
    renderApp()
    act(() => {
      useVideoPresentation.getState().select('videoPersonal00000001')
    })
    const host = useVideoPresentation.getState().host
    expect(host).not.toBeNull()

    render(<MoviePlayerOverlay title="Fixture movie" videoId="videoPersonal00000001" onClose={vi.fn()} />)

    expect(screen.getByRole('dialog', { name: 'Fixture movie' })).toContainElement(host)
  })

  it('never takes the party video, which stays on the stage', async () => {
    joinParty()
    renderApp()
    await loadPartyVideo()
    const video = theVideo()

    render(<MoviePlayerOverlay title="Arrival" videoId={PARTY_VIDEO} onClose={vi.fn()} />)

    expect(screen.getByRole('dialog', { name: 'Arrival' })).not.toContainElement(video)
    expect(screen.getByTestId('party-stage-video')).toContainElement(video)
  })
})
