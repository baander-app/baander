import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  act,
  cleanup,
  fireEvent,
  screen,
  waitFor,
  within
} from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { render } from '../../../../../tests/test-utils'
import type { VideoExtraResource, VideoVersionResourceSource } from '@/shared/api-client/gen/endpoints'
import type { DiscMenuTitle } from '../../api/disc-menu-api'
import { DISC_MENU_PARKED_MS } from '../../services/disc-menu-session'
import { useVideoPresentation } from '../../stores/video-presentation-store'
import { MovieDetailPage } from '../MovieDetailPage'

const { request, playingVideo, firstSource, lastSource, extraDisc, discMenu } = vi.hoisted(() => ({
  request: vi.fn(),
  playingVideo: { publicId: 'last-video', titleId: 'movie' },
  firstSource: {
    current: {
      kind: 'file',
      format: null,
      name: null,
      menu: false,
      playable: true,
      unavailableReason: null,
    } as VideoVersionResourceSource,
  },
  lastSource: {
    current: {
      kind: 'file',
      format: null,
      name: null,
      menu: false,
      playable: true,
      unavailableReason: null,
    } as VideoVersionResourceSource,
  },
  extraDisc: { current: null as VideoExtraResource['disc'] },
  /** The page's disc menu session as the mocked hook reports it. */
  discMenu: {
    /** Each session the page holds, as `video#opening`, or null between sessions. */
    sources: [] as (string | null)[],
    status: 'menu' as 'menu' | 'content',
    failure: null as string | null,
    handlers: null as { onTitle: (title: DiscMenuTitle) => void; onMenu: () => void } | null,
    togglePopup: vi.fn<(seconds: number) => boolean>(),
    returnToMenu: vi.fn<(seconds: number) => boolean>(),
    titleEnded: vi.fn<() => void>(),
    close: vi.fn<() => void>(),
  },
}))

const SCENE: DiscMenuTitle = {
  videoPublicId: 'scene-title',
  number: 1,
  sequence: 1,
  chapter: 17,
  startSeconds: 3819.673333,
  audioStream: 0,
  audioLanguage: 'en',
  subtitleStream: null,
  subtitleLanguage: null,
}

// The party entries have their own tests; here the movie's menu and player go without them.
vi.mock('@/features/party/hooks/use-party-item-actions', () => ({ usePartyItemActions: () => () => [] }))
vi.mock('@/features/party/components/PartyInviteButton', () => ({ PartyInviteButton: () => null }))
vi.mock('@/features/catalog/hooks/use-disc-menu-session', () => ({
  useDiscMenuSession: (videoPublicId: string | null, handlers: NonNullable<typeof discMenu.handlers>, opening = 0) => {
    const source = videoPublicId === null ? null : `${videoPublicId}#${opening}`
    if (discMenu.sources.at(-1) !== source) discMenu.sources.push(source)
    discMenu.handlers = handlers
    return {
      view: { session: videoPublicId === null ? null : { status: discMenu.status }, failure: discMenu.failure },
      controls: {
        returnToMenu: discMenu.returnToMenu,
        titleEnded: discMenu.titleEnded,
        togglePopup: discMenu.togglePopup,
        key: vi.fn(),
        close: discMenu.close,
      },
    }
  },
}))

vi.mock('@/shared/api-client/gen/endpoints', () => ({
  // The player reads an episode only once the session advanced to it, which a movie never does.
  useTvEpisodeShow: () => ({ data: undefined }),
  useGetMovieShow: () => ({
    data: {
      data: {
        publicId: 'movie',
        title: 'Fixture movie',
        defaultVideoPublicId: 'last-video',
        metadataSource: 'tmdb',
        videos: [
          {
            publicId: 'first-video',
            width: 1280,
            height: 720,
            duration: 180,
            positionSeconds: 18,
            source: firstSource.current,
          },
          {
            publicId: 'last-video',
            width: 1920,
            height: 1080,
            duration: 180,
            positionSeconds: 32,
            source: lastSource.current,
          },
        ],
        extras: [{
          placementPublicId: 'extra-placement',
          videoPublicId: 'extra-video',
          kind: 'behind_the_scenes',
          duration: 60,
          positionSeconds: 12,
          disc: extraDisc.current,
        }],
      }
    },
    isLoading: false,
    isError: false,
    refetch: vi.fn()
  }),
  usePutActivityWatchedUpdate: () => ({ isPending: false }),
}))
vi.mock('@/features/session/hooks/use-playback-session', () => ({
  usePlaybackSession: () => ({
    snapshot: {
      media: {
        kind: 'video',
        publicId: playingVideo.publicId,
        viewing: { titleKind: 'movie', titleId: playingVideo.titleId },
      },
      position: 3,
      activeIncarnationId: 'local',
      destinations: [],
      observedState: 'paused'
    },
    endpoint: { incarnationId: 'local' },
    connected: true
  })
}))
vi.mock('@/features/session/components/PlaybackDestinationSelector', () => ({
  PlaybackDestinationSelector: () => <span>Destinations</span>
}))
vi.mock('@/features/session/services/playback-execution', async importOriginal => ({
  ...await importOriginal<typeof import('@/features/session/services/playback-execution')>(),
  requestPlayback: request
}))
vi.mock('@/features/catalog/hooks/use-video-playback-information', () => ({
  useVideoPlaybackInformation: () => ({
    data: undefined,
    previewUrl: null,
    isPending: false,
    isError: false
  })
}))
vi.mock('@/features/catalog/components/WorkPeople', () => ({
  WorkPeople: () => <section aria-label="Credits" />
}))
vi.mock('@/features/catalog/components/DiscMenuOverlay', () => ({
  DiscMenuOverlay: ({ open, onClose, titleSeconds }: { open: boolean; onClose: () => void; titleSeconds?: number }) => open ? (
    <section aria-label="Disc menu fixture" data-title-seconds={titleSeconds}>
      <span>Menu of {discMenu.sources.at(-1)}</span>
      <button type="button" onClick={() => {
        discMenu.status = 'content'
        discMenu.handlers?.onTitle(SCENE)
      }}>Choose scene</button>
      <button type="button" onClick={() => {
        discMenu.status = 'content'
        discMenu.handlers?.onTitle({ ...SCENE, videoPublicId: 'extra-video', number: 7, chapter: 1, startSeconds: 5 })
      }}>Choose extra</button>
      <button type="button" onClick={onClose}>Leave menu</button>
    </section>
  ) : null
}))
vi.mock('@/features/catalog/components/MovieMetadata', () => ({
  MovieMetadata: () => <p>Movie metadata</p>
}))

afterEach(() => {
  cleanup()
  vi.useRealTimers()
})
beforeEach(() => {
  request.mockReset().mockResolvedValue(undefined)
  firstSource.current = { kind: 'file', format: null, name: null, menu: false, playable: true, unavailableReason: null }
  lastSource.current = { kind: 'file', format: null, name: null, menu: false, playable: true, unavailableReason: null }
  extraDisc.current = null
  discMenu.sources = []
  discMenu.status = 'menu'
  discMenu.failure = null
  discMenu.handlers = null
  discMenu.returnToMenu.mockReset().mockReturnValue(true)
  discMenu.togglePopup.mockReset()
  discMenu.titleEnded.mockReset()
  discMenu.close.mockReset()
  playingVideo.publicId = 'last-video'
  playingVideo.titleId = 'movie'
  useVideoPresentation.getState().publish({ videoId: 'last-video', state: null, error: null })
})

function renderMovie() {
  render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter initialEntries={['/movies/movie']}>
        <Routes>
          <Route path="/movies/:publicId" element={<MovieDetailPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>
  )
}

describe('movie player launcher', () => {
  it('retains the launching button behind the modal and returns focus after close', async () => {
    renderMovie()
    const launcher = screen.getByRole('button', { name: 'Play' })
    launcher.focus()
    fireEvent.click(launcher)

    const dialog = screen.getByRole('dialog', { name: 'Fixture movie' })
    expect(launcher).toBeInTheDocument()
    expect(launcher).not.toHaveFocus()
    expect(screen.getByText('Movie metadata')).toBeInTheDocument()

    fireEvent.click(within(dialog).getByRole('button', { name: 'Back' }))

    await waitFor(() => expect(dialog).not.toBeInTheDocument())
    await waitFor(() => expect(launcher).toHaveFocus())
    expect(screen.getByRole('button', { name: 'Play' })).toBe(launcher)
    expect(request).toHaveBeenCalledExactlyOnceWith({
      action: 'stop-local-video',
      incarnationId: 'local',
      videoId: 'last-video'
    })
  })

  it('keeps the modal and retained launcher when the scoped stop fails', async () => {
    renderMovie()
    const launcher = screen.getByRole('button', { name: 'Play' })
    launcher.focus()
    fireEvent.click(launcher)
    const dialog = screen.getByRole('dialog', { name: 'Fixture movie' })
    request.mockRejectedValueOnce(new Error('Playback revision conflict.'))

    fireEvent.click(within(dialog).getByRole('button', { name: 'Back' }))

    await waitFor(() =>
      expect(within(dialog).getByRole('alert')).toHaveTextContent(
        'Playback revision conflict.'
      )
    )
    expect(dialog).toBeInTheDocument()
    expect(launcher).toBeInTheDocument()
    expect(launcher).not.toHaveFocus()
  })

  it('resumes the selected version and shows the TMDB credit', async () => {
    playingVideo.publicId = 'unrelated-video'
    renderMovie()

    expect(screen.getByRole('img', { name: 'TMDB' })).toBeInTheDocument()
    expect(screen.getByText('This product uses the TMDB API but is not endorsed or certified by TMDB.')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Play' }))

    expect(await screen.findByRole('dialog', { name: 'Fixture movie' })).toBeInTheDocument()
    expect(request).toHaveBeenCalledExactlyOnceWith({
      action: 'load',
      media: {
        kind: 'video',
        publicId: 'last-video',
        viewing: { titleKind: 'movie', titleId: 'movie' },
      },
      position: 32,
      desiredState: 'playing',
      abandon: expect.any(AbortSignal),
    })
  })

  it('uses the chosen version and its saved position for Play', async () => {
    playingVideo.publicId = 'unrelated-video'
    renderMovie()

    const versionMenu = screen.getByRole('button', { name: 'Movie version' })
    expect(versionMenu).toHaveTextContent('Version 2 · 1920 × 1080')
    fireEvent.keyDown(versionMenu, { key: 'Enter' })
    fireEvent.click(await screen.findByRole('menuitemradio', { name: 'Version 1 · 1280 × 720' }))

    expect(versionMenu).toHaveTextContent('Version 1 · 1280 × 720')
    expect(request).not.toHaveBeenCalled()
    fireEvent.click(screen.getByRole('button', { name: 'Play' }))

    expect(await screen.findByRole('dialog', { name: 'Fixture movie' })).toBeInTheDocument()
    expect(request).toHaveBeenCalledExactlyOnceWith({
      action: 'load',
      media: {
        kind: 'video',
        publicId: 'first-video',
        viewing: { titleKind: 'movie', titleId: 'movie' },
      },
      position: 18,
      desiredState: 'playing',
      abandon: expect.any(AbortSignal),
    })
  })

  it('resumes an extra under its own placement context', async () => {
    renderMovie()
    fireEvent.click(screen.getByRole('button', { name: 'Resume Behind the scenes' }))

    expect(await screen.findByRole('dialog', { name: 'Behind the scenes' })).toBeInTheDocument()
    expect(request).toHaveBeenCalledExactlyOnceWith({
      action: 'load',
      media: {
        kind: 'video',
        publicId: 'extra-video',
        viewing: { titleKind: 'extra', titleId: 'extra-placement' },
      },
      position: 12,
      desiredState: 'playing',
      abandon: expect.any(AbortSignal),
    })
  })

  it('queues the movie behind the load of an extra the viewer left, even when the movie is still active', async () => {
    let completeExtra!: () => void
    const extraLoad = new Promise<void>(resolve => {
      completeExtra = resolve
    })
    request
      .mockReturnValueOnce(extraLoad)
      .mockResolvedValueOnce(undefined)
      .mockImplementationOnce(async () => {
        await extraLoad
      })
    renderMovie()

    fireEvent.click(screen.getByRole('button', { name: 'Resume Behind the scenes' }))
    const extra = screen.getByRole('dialog', { name: 'Behind the scenes' })
    fireEvent.click(within(extra).getByRole('button', { name: 'Back' }))
    await waitFor(() => expect(extra).not.toBeInTheDocument())
    fireEvent.click(screen.getByRole('button', { name: 'Play' }))

    expect(request).toHaveBeenCalledTimes(3)
    expect(request).toHaveBeenLastCalledWith({
      action: 'load',
      media: {
        kind: 'video',
        publicId: 'last-video',
        viewing: { titleKind: 'movie', titleId: 'movie' },
      },
      position: 3,
      desiredState: 'playing',
      abandon: expect.any(AbortSignal),
    })

    await act(async () => completeExtra())

    expect(screen.getByRole('dialog', { name: 'Fixture movie' })).toBeInTheDocument()
    expect(screen.queryByRole('dialog', { name: 'Behind the scenes' })).not.toBeInTheDocument()
  })

  it('opens the same file under a different title without losing the current position', async () => {
    playingVideo.titleId = 'another-movie'
    renderMovie()

    fireEvent.click(screen.getByRole('button', { name: 'Play' }))

    expect(await screen.findByRole('dialog', { name: 'Fixture movie' })).toBeInTheDocument()
    expect(request).toHaveBeenCalledExactlyOnceWith({
      action: 'load',
      media: {
        kind: 'video',
        publicId: 'last-video',
        viewing: { titleKind: 'movie', titleId: 'movie' },
      },
      position: 3,
      desiredState: 'playing',
      abandon: expect.any(AbortSignal),
    })
  })

  async function chooseDiscScene(format: 'dvd' | 'bluray' = 'dvd', choice = 'Choose scene') {
    firstSource.current = { kind: 'disc', format, name: 'Disc 1', menu: true, playable: true, unavailableReason: null }
    playingVideo.publicId = 'unrelated-video'
    renderMovie()

    expect(screen.queryByRole('button', { name: 'Disc menu' }) !== null).toBe(lastSource.current.menu && lastSource.current.playable)
    const versionMenu = screen.getByRole('button', { name: 'Movie version' })
    fireEvent.keyDown(versionMenu, { key: 'Enter' })
    fireEvent.click(await screen.findByRole('menuitemradio', { name: format === 'bluray' ? 'Version 1 · Blu-ray' : 'Version 1 · DVD' }))
    fireEvent.click(screen.getByRole('button', { name: 'Disc menu' }))

    const menu = await screen.findByRole('region', { name: 'Disc menu fixture' })
    expect(menu).toHaveTextContent('Menu of first-video')
    fireEvent.click(within(menu).getByRole('button', { name: choice }))

    await screen.findByRole('dialog', { name: 'Fixture movie' })
    // The scene's picture plays: the player ends the start wait at its first frame.
    act(() => useVideoPresentation.getState().updateWaiting(() => null))
  }

  it('shows the disc menu again over a title whose player never opened, in the same session', async () => {
    firstSource.current = { kind: 'disc', format: 'dvd', name: 'Disc 1', menu: true, playable: true, unavailableReason: null }
    request.mockRejectedValue(new Error('The title could not be loaded.'))
    renderMovie()

    fireEvent.keyDown(screen.getByRole('button', { name: 'Movie version' }), { key: 'Enter' })
    fireEvent.click(await screen.findByRole('menuitemradio', { name: 'Version 1 · DVD' }))
    fireEvent.click(screen.getByRole('button', { name: 'Disc menu' }))
    fireEvent.click(within(await screen.findByRole('region', { name: 'Disc menu fixture' })).getByRole('button', { name: 'Choose scene' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The title could not be loaded.')
    expect(screen.queryByRole('dialog', { name: 'Fixture movie' })).not.toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Disc menu' }))

    expect(screen.getByRole('region', { name: 'Disc menu fixture' })).toBeInTheDocument()
    expect(discMenu.returnToMenu).not.toHaveBeenCalled()
    expect(discMenu.sources).toEqual([null, 'first-video#1'])
  })

  it('opens the disc menu of a DVD version and plays the title it selects', async () => {
    await chooseDiscScene()

    expect(request).toHaveBeenCalledExactlyOnceWith({
      action: 'load',
      media: {
        kind: 'video',
        publicId: 'scene-title',
        viewing: { titleKind: 'movie', titleId: 'movie' },
      },
      position: 3819.673333,
      desiredState: 'playing',
      abandon: expect.any(AbortSignal),
    })
    expect(screen.queryByRole('region', { name: 'Disc menu fixture' })).not.toBeInTheDocument()
    expect(discMenu.sources).toEqual([null, 'first-video#1'])
  })

  it('plays a title the disc menu starts under the extra the movie lists it as', async () => {
    await chooseDiscScene('dvd', 'Choose extra')

    expect(request).toHaveBeenCalledExactlyOnceWith({
      action: 'load',
      media: {
        kind: 'video',
        publicId: 'extra-video',
        viewing: { titleKind: 'extra', titleId: 'extra-placement' },
      },
      position: 5,
      desiredState: 'playing',
      abandon: expect.any(AbortSignal),
    })
  })

  it('returns from the playing disc title to the disc menu and keeps its session', async () => {
    await chooseDiscScene()

    fireEvent.click(within(screen.getByRole('dialog', { name: 'Fixture movie' })).getByRole('button', { name: 'Disc menu' }))

    expect(await screen.findByRole('region', { name: 'Disc menu fixture' })).toHaveAttribute('data-title-seconds', '0')
    expect(discMenu.returnToMenu).toHaveBeenCalledExactlyOnceWith(0)
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Fixture movie' })).not.toBeInTheDocument())
    expect(discMenu.sources).toEqual([null, 'first-video#1'])

    fireEvent.click(screen.getByRole('button', { name: 'Leave menu' }))

    expect(discMenu.sources).toEqual([null, 'first-video#1', null])
  })

  it('moves the playing disc title to a position the disc jumps to within it', async () => {
    await chooseDiscScene()
    request.mockClear()

    act(() => discMenu.handlers?.onTitle({ ...SCENE, sequence: 2, startSeconds: 4210.5 }))

    expect(request).toHaveBeenCalledExactlyOnceWith({ action: 'seek', position: 4210.5 })
    expect(screen.getByRole('dialog', { name: 'Fixture movie' })).toBeInTheDocument()
  })

  it('offers no pop-up menu over a DVD title', async () => {
    await chooseDiscScene()

    expect(within(screen.getByRole('dialog', { name: 'Fixture movie' })).queryByRole('button', { name: 'Pop-up menu' })).not.toBeInTheDocument()
  })

  it('calls the pop-up menu of a playing Blu-ray title at the viewer\'s position', async () => {
    await chooseDiscScene('bluray')
    discMenu.togglePopup.mockReturnValue(true)

    fireEvent.click(within(screen.getByRole('dialog', { name: 'Fixture movie' })).getByRole('button', { name: 'Pop-up menu' }))

    expect(discMenu.togglePopup).toHaveBeenCalledExactlyOnceWith(0)
    expect(screen.getByRole('dialog', { name: 'Fixture movie' })).toBeInTheDocument()
  })

  it('reports the end of a disc title', async () => {
    await chooseDiscScene()

    act(() => useVideoPresentation.getState().publish({ videoId: 'scene-title', state: 'playing' }))
    act(() => useVideoPresentation.getState().publish({ state: 'ended' }))

    expect(discMenu.titleEnded).toHaveBeenCalledTimes(1)
  })

  /** Plays the chosen scene to a position and closes its player the way the runtime stops it. */
  async function closeDiscScene() {
    request.mockImplementation(async (intent: { action: string }) => {
      if (intent.action === 'stop-local-video') {
        useVideoPresentation.getState().select('')
      }
    })
    act(() => useVideoPresentation.getState().publish({ videoId: 'scene-title', state: 'playing', currentTime: 4012.25 }))

    fireEvent.click(within(screen.getByRole('dialog', { name: 'Fixture movie' })).getByRole('button', { name: 'Back' }))
    // The stop answers at once; no timer is involved, so this also holds under fake timers.
    await act(async () => undefined)

    expect(screen.queryByRole('dialog', { name: 'Fixture movie' })).not.toBeInTheDocument()
    expect(screen.queryByRole('region', { name: 'Disc menu fixture' })).not.toBeInTheDocument()
    request.mockReset().mockResolvedValue(undefined)
  }

  async function parkDiscScene(format: 'dvd' | 'bluray' = 'dvd') {
    await chooseDiscScene(format)
    await closeDiscScene()
  }

  it('parks the disc session when the title\'s player closes and returns to the menu from where the viewer left', async () => {
    await parkDiscScene()

    expect(discMenu.sources).toEqual([null, 'first-video#1'])
    expect(discMenu.close).not.toHaveBeenCalled()

    fireEvent.click(screen.getByRole('button', { name: 'Disc menu' }))

    expect(discMenu.returnToMenu).toHaveBeenCalledExactlyOnceWith(4012.25)
    expect(await screen.findByRole('region', { name: 'Disc menu fixture' })).toHaveAttribute('data-title-seconds', '4012.25')
    expect(discMenu.sources).toEqual([null, 'first-video#1'])
  })

  it('ends a parked disc session after five minutes, then opens a new one', async () => {
    await chooseDiscScene()
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    await closeDiscScene()

    act(() => vi.advanceTimersByTime(DISC_MENU_PARKED_MS - 1))

    expect(discMenu.sources).toEqual([null, 'first-video#1'])

    act(() => vi.advanceTimersByTime(1))

    expect(discMenu.sources).toEqual([null, 'first-video#1', null])

    fireEvent.click(screen.getByRole('button', { name: 'Disc menu' }))

    expect(discMenu.returnToMenu).not.toHaveBeenCalled()
    expect(screen.getByRole('region', { name: 'Disc menu fixture' })).not.toHaveAttribute('data-title-seconds')
    expect(discMenu.sources).toEqual([null, 'first-video#1', null, 'first-video#1'])
  })

  it('opens a new session when the parked one can no longer return to its menu', async () => {
    await parkDiscScene()
    discMenu.failure = 'The disc menu stopped responding. Close it and open it again.'
    discMenu.returnToMenu.mockReturnValue(false)

    fireEvent.click(screen.getByRole('button', { name: 'Disc menu' }))

    expect(discMenu.returnToMenu).toHaveBeenCalledExactlyOnceWith(4012.25)
    expect(screen.getByRole('region', { name: 'Disc menu fixture' })).not.toHaveAttribute('data-title-seconds')
    expect(discMenu.sources).toEqual([null, 'first-video#1', 'first-video#2'])
  })

  it('ends a parked disc session that reaches a menu on its own, without showing it', async () => {
    await parkDiscScene()

    act(() => {
      discMenu.status = 'menu'
      discMenu.handlers?.onMenu()
    })

    expect(screen.queryByRole('region', { name: 'Disc menu fixture' })).not.toBeInTheDocument()
    expect(discMenu.sources).toEqual([null, 'first-video#1', null])
  })

  it('plays no title a parked disc starts and calls the menu from that title\'s start', async () => {
    await parkDiscScene()

    act(() => discMenu.handlers?.onTitle({ ...SCENE, number: 2, sequence: 2, startSeconds: 12.5 }))

    expect(request).not.toHaveBeenCalled()
    expect(screen.queryByRole('dialog', { name: 'Fixture movie' })).not.toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Disc menu' }))

    expect(discMenu.returnToMenu).toHaveBeenCalledExactlyOnceWith(12.5)
  })

  it('ends a parked disc session when the movie plays, without disc controls in its player', async () => {
    await parkDiscScene('bluray')

    fireEvent.click(screen.getByRole('button', { name: 'Play' }))

    expect(discMenu.close).toHaveBeenCalledTimes(1)
    expect(discMenu.sources).toEqual([null, 'first-video#1', null])
    const player = await screen.findByRole('dialog', { name: 'Fixture movie' })
    expect(within(player).queryByRole('button', { name: 'Disc menu' })).not.toBeInTheDocument()
    expect(within(player).queryByRole('button', { name: 'Pop-up menu' })).not.toBeInTheDocument()
  })

  it('ends a parked disc session when an extra plays, without disc controls in its player', async () => {
    await parkDiscScene('bluray')

    fireEvent.click(screen.getByRole('button', { name: 'Resume Behind the scenes' }))

    expect(discMenu.close).toHaveBeenCalledTimes(1)
    expect(discMenu.sources).toEqual([null, 'first-video#1', null])
    const player = await screen.findByRole('dialog', { name: 'Behind the scenes' })
    expect(within(player).queryByRole('button', { name: 'Disc menu' })).not.toBeInTheDocument()
    expect(within(player).queryByRole('button', { name: 'Pop-up menu' })).not.toBeInTheDocument()
  })

  it('opens no disc menu for a version the server cannot play and leaves a parked session alone', async () => {
    lastSource.current = {
      kind: 'disc',
      format: 'bluray',
      name: 'Disc 1',
      menu: true,
      playable: false,
      unavailableReason: 'disc_title_requires_encoding',
    }
    await parkDiscScene()

    fireEvent.keyDown(screen.getByRole('button', { name: 'Movie version' }), { key: 'Enter' })
    fireEvent.click(await screen.findByRole('menuitemradio', { name: 'Version 2 · Blu-ray' }))

    expect(screen.getByText('This disc needs a server that encodes video.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Disc menu' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Play' })).not.toBeInTheDocument()
    expect(discMenu.close).not.toHaveBeenCalled()
    expect(discMenu.sources).toEqual([null, 'first-video#1'])

    fireEvent.keyDown(screen.getByRole('button', { name: 'Movie version' }), { key: 'Enter' })
    fireEvent.click(await screen.findByRole('menuitemradio', { name: 'Version 1 · DVD' }))
    fireEvent.click(screen.getByRole('button', { name: 'Disc menu' }))

    expect(discMenu.returnToMenu).toHaveBeenCalledExactlyOnceWith(4012.25)
    expect(discMenu.sources).toEqual([null, 'first-video#1'])
  })

  it('replaces a parked disc session when the menu of another disc opens', async () => {
    lastSource.current = { kind: 'disc', format: 'dvd', name: 'Disc 1', menu: true, playable: true, unavailableReason: null }
    await parkDiscScene()

    fireEvent.keyDown(screen.getByRole('button', { name: 'Movie version' }), { key: 'Enter' })
    fireEvent.click(await screen.findByRole('menuitemradio', { name: 'Version 2 · DVD' }))
    fireEvent.click(screen.getByRole('button', { name: 'Disc menu' }))

    expect(discMenu.returnToMenu).not.toHaveBeenCalled()
    expect(await screen.findByRole('region', { name: 'Disc menu fixture' })).toHaveTextContent('Menu of last-video#2')
    expect(discMenu.sources).toEqual([null, 'first-video#1', 'last-video#2'])
  })

  it('opens the menu of a disc that adds only extras', async () => {
    extraDisc.current = { name: 'Bonus disc', format: 'dvd', title: 3 }
    playingVideo.publicId = 'unrelated-video'
    renderMovie()

    fireEvent.click(screen.getByRole('button', { name: 'Disc menu' }))
    fireEvent.click(within(await screen.findByRole('region', { name: 'Disc menu fixture' })).getByRole('button', { name: 'Choose extra' }))

    expect(discMenu.sources).toEqual([null, 'extra-video#1'])
    expect(await screen.findByRole('dialog', { name: 'Fixture movie' })).toBeInTheDocument()
    expect(request).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
      media: { kind: 'video', publicId: 'extra-video', viewing: { titleKind: 'extra', titleId: 'extra-placement' } },
      position: 5,
    }))
  })

  it('names the discs when the movie has several with a menu', async () => {
    lastSource.current = { kind: 'disc', format: 'dvd', name: 'Film disc', menu: true, playable: true, unavailableReason: null }
    extraDisc.current = { name: 'Bonus disc', format: 'dvd', title: 3 }
    renderMovie()

    fireEvent.keyDown(screen.getByRole('button', { name: 'Disc menu' }), { key: 'Enter' })
    expect((await screen.findAllByRole('menuitem')).map(item => item.textContent)).toEqual(['Film disc', 'Bonus disc'])
    fireEvent.click(screen.getByRole('menuitem', { name: 'Bonus disc' }))

    expect(await screen.findByRole('region', { name: 'Disc menu fixture' })).toHaveTextContent('Menu of extra-video#1')
  })

  it('offers one menu for a disc that holds both the film and extras', () => {
    lastSource.current = { kind: 'disc', format: 'dvd', name: 'Film disc', menu: true, playable: true, unavailableReason: null }
    extraDisc.current = { name: 'Film disc', format: 'dvd', title: 3 }
    renderMovie()

    fireEvent.click(screen.getByRole('button', { name: 'Disc menu' }))

    expect(discMenu.sources).toEqual([null, 'last-video#1'])
  })

  it('withdraws the disc controls of a playing Blu-ray title once its disc menu fails and says why', async () => {
    await chooseDiscScene('bluray')
    const player = screen.getByRole('dialog', { name: 'Fixture movie' })

    expect(within(player).getByRole('button', { name: 'Disc menu' })).toBeInTheDocument()
    expect(within(player).queryByText(/The disc menu stopped working/)).not.toBeInTheDocument()

    discMenu.failure = 'The disc menu stopped responding. Close it and open it again.'
    act(() => useVideoPresentation.getState().publish({ videoId: 'scene-title', state: 'playing' }))
    act(() => useVideoPresentation.getState().publish({ state: 'ended' }))

    expect(within(player).queryByRole('button', { name: 'Disc menu' })).not.toBeInTheDocument()
    expect(within(player).queryByRole('button', { name: 'Pop-up menu' })).not.toBeInTheDocument()
    expect(within(player).getByText('The disc menu stopped working. Close the player, then open the disc menu again.')).toHaveAttribute('role', 'status')
    expect(discMenu.titleEnded).not.toHaveBeenCalled()
  })

  it('says why the server cannot play a disc version in place of Play and keeps the other version playable', async () => {
    firstSource.current = {
      kind: 'disc',
      format: 'dvd',
      name: 'Disc 1',
      menu: false,
      playable: false,
      unavailableReason: 'disc_title_requires_encoding',
    }
    playingVideo.publicId = 'unrelated-video'
    renderMovie()

    const versionMenu = screen.getByRole('button', { name: 'Movie version' })
    fireEvent.keyDown(versionMenu, { key: 'Enter' })
    fireEvent.click(await screen.findByRole('menuitemradio', { name: 'Version 1 · DVD' }))

    expect(screen.getByText('This disc needs a server that encodes video.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Play' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Disc menu' })).not.toBeInTheDocument()
    fireEvent.keyDown(screen.getByRole('button', { name: 'Options for Fixture movie' }), { key: 'Enter' })
    expect(await screen.findByRole('menuitem', { name: 'Mark as watched' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: /^(Play|Resume)$/ })).not.toBeInTheDocument()
    fireEvent.keyDown(screen.getByRole('menu'), { key: 'Escape' })

    fireEvent.keyDown(versionMenu, { key: 'Enter' })
    fireEvent.click(await screen.findByRole('menuitemradio', { name: 'Version 2 · 1920 × 1080' }))

    expect(screen.queryByText('This disc needs a server that encodes video.')).not.toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Play' }))

    expect(await screen.findByRole('dialog', { name: 'Fixture movie' })).toBeInTheDocument()
    expect(request).toHaveBeenCalledExactlyOnceWith({
      action: 'load',
      media: {
        kind: 'video',
        publicId: 'last-video',
        viewing: { titleKind: 'movie', titleId: 'movie' },
      },
      position: 32,
      desiredState: 'playing',
      abandon: expect.any(AbortSignal),
    })
  })

  it('offers no disc menu in the player of an ordinary title', async () => {
    renderMovie()

    fireEvent.click(screen.getByRole('button', { name: 'Play' }))

    const player = await screen.findByRole('dialog', { name: 'Fixture movie' })
    expect(within(player).queryByRole('button', { name: 'Disc menu' })).not.toBeInTheDocument()
  })
})
