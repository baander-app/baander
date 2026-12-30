import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import userEvent from '@testing-library/user-event'
import { act, cleanup, fireEvent, screen, waitFor } from '@testing-library/react'
import { render } from '../../../../../tests/test-utils'
import { PlaybackIntentRefused } from '@/features/session/services/playback-execution'
import { UNCONFIRMED_PLAYBACK_REFUSAL } from '@/features/session/services/playback-status'
import { createShortcutDefinitions, type ShortcutDependencies } from '@/shared/lib/shortcut-definitions'
import { abandonInputWait, requestWait, type PlaybackWaiting } from '../../hooks/playback-waiting'
import { MoviePlayerOverlay } from '../MoviePlayerOverlay'

const { playback, session, request, loadVideo, intros, nextEpisode, information } = vi.hoisted(() => ({
  loadVideo: vi.fn(),
  intros: { data: undefined as Array<{ episodePublicId: string; type: "intro"; start: number; end: number }> | undefined },
  request: vi.fn(),
  nextEpisode: { data: undefined as undefined | { data: { name: string; videos: []; stillUrl?: string | null } } },
  information: {
    data: undefined as undefined | {
      chapters: []
      preview: { state: 'ready'; url: null; interval: number; width: number; height: number; columns: number; count: number }
    },
    previewUrl: null as string | null
  },
  session: {
    snapshot: {
      media: { kind: 'video', publicId: 'video', viewing: undefined as { titleKind: string; titleId: string } | undefined },
      viewing: undefined as { generation: string; previousGeneration: string | null; cancelled: boolean } | undefined,
      position: 3,
      activeIncarnationId: 'local' as string | null,
      transfer: null as { targetIncarnationId: string } | null,
      activeDestinationId: 'destination',
      destinations: [
        {
          destinationId: 'destination',
          incarnationId: 'local',
          capabilities: ['volume'],
          available: true,
          observedVolume: 1
        }
      ],
      desiredState: 'playing',
      observedState: 'playing'
    },
    endpoint: { incarnationId: 'local' } as { incarnationId: string } | null,
    connected: true
  },
  playback: {
    currentTime: 3,
    duration: 180,
    pendingSeekPosition: null as number | null,
    seekTo: vi.fn(),
    videoId: 'video',
    host: null as HTMLDivElement | null,
    episodeCountdown: null as { generation: string; title: string; seconds: number; cancel: () => void } | null,
    error: null as string | null,
    state: null as string | null,
    dismissError: vi.fn(),
    waiting: null as PlaybackWaiting | null,
    beginWaiting: vi.fn(),
    abandonWaiting: vi.fn(),
    reportError: vi.fn(),
    publish: vi.fn()
  }
}))
// Invite people has its own tests; here it reports what the overlay hands it, and lands at once.
vi.mock('@/features/party/components/PartyInviteButton', () => ({
  PartyInviteButton: ({ kind, playback, onEntered }: { kind: string; playback: () => unknown; onEntered?: () => void }) => (
    <button type="button" data-kind={kind} onClick={event => {
      event.currentTarget.value = JSON.stringify(playback())
      onEntered?.()
    }}>
      Invite people
    </button>
  ),
}))
vi.mock('@/shared/api-client/gen/endpoints', async importOriginal => ({
  ...await importOriginal<typeof import('@/shared/api-client/gen/endpoints')>(),
  useTvEpisodeShow: () => nextEpisode
}))
vi.mock('@/features/catalog/stores/video-presentation-store', () => ({
  useVideoPresentation: Object.assign(
    (selector: (state: typeof playback) => unknown) => selector(playback),
    { getState: () => playback }
  )
}))
vi.mock('@/features/session/hooks/use-playback-session', () => ({
  usePlaybackSession: () => session
}))
vi.mock('@/features/session/components/PlaybackDestinationSelector', () => ({
  PlaybackDestinationSelector: () => <span>Destinations</span>
}))
vi.mock('@/features/catalog/hooks/use-video-intro-segments', async importOriginal => ({
  ...await importOriginal<typeof import('../../hooks/use-video-intro-segments')>(),
  useVideoIntroSegments: () => intros
}))
vi.mock('@/features/catalog/hooks/use-video-playback-information', () => ({
  useVideoPlaybackInformation: () => ({
    ...information,
    isPending: false,
    isError: false
  })
}))
vi.mock('@/shared/hooks/use-image-blob', () => ({
  useImageBlob: (url?: string | null) => ({ src: url ? `blob:${url}` : null, isLoading: false })
}))
vi.mock('@/features/catalog/services/video-playback', () => ({
  requestVideoPlayback: loadVideo
}))
vi.mock('@/features/session/services/playback-execution', async importOriginal => ({
  ...await importOriginal<typeof import('@/features/session/services/playback-execution')>(),
  requestPlayback: request
}))

afterEach(() => {
  cleanup()
  vi.useRealTimers()
  Reflect.deleteProperty(document.documentElement, 'requestFullscreen')
})
beforeEach(() => {
  intros.data = undefined
  nextEpisode.data = undefined
  playback.episodeCountdown = null
  session.snapshot.viewing = undefined
  session.snapshot.media.viewing = undefined
  playback.currentTime = 3
  playback.duration = 180
  session.snapshot.position = 3
  request.mockReset()
  request.mockResolvedValue(undefined)
  playback.reportError.mockReset()
  session.snapshot.media.publicId = 'video'
  session.snapshot.activeIncarnationId = 'local'
  session.snapshot.transfer = null
  playback.error = null
  playback.state = null
  playback.dismissError.mockReset().mockImplementation((message: string) => {
    if (playback.error === message) playback.error = null
  })
  loadVideo.mockReset().mockReturnValue(new Promise<void>(() => {}))
  playback.waiting = null
  // The store's own transition, applied to this fixture's state.
  playback.beginWaiting.mockReset().mockImplementation((cause: 'skip' | 'start', target: number | null) => {
    playback.waiting = requestWait(playback.waiting, cause, target, performance.now())
  })
  playback.abandonWaiting.mockReset().mockImplementation((startedAt: number) => {
    playback.waiting = abandonInputWait(playback.waiting, startedAt)
  })
  information.data = undefined
  information.previewUrl = null
  session.snapshot.desiredState = 'playing'
  session.snapshot.observedState = 'playing'
  session.endpoint = { incarnationId: 'local' }
  playback.videoId = 'video'
  playback.host = null
  playback.pendingSeekPosition = null
  session.snapshot.destinations.length = 1
  session.snapshot.destinations[0].capabilities = ['volume']
})

function renderOverlay(onClose: () => void = vi.fn(), startSeconds = 0) {
  render(
    <MoviePlayerOverlay
      title="Fixture movie"
      videoId="video"
      startSeconds={startSeconds}
      onClose={onClose}
    />
  )
}

function sliderRoot(name: string) {
  return screen
    .getByRole('slider', { name })
    .closest('[data-slot="slider"]') as HTMLElement
}

function controlsRow() {
  return screen.getByRole('button', { name: 'Pause' })
    .parentElement as HTMLElement
}

describe('movie overlay control layout', () => {
  it('bounds the volume control so the seek slider is the only full-width slider', () => {
    renderOverlay()
    const row = controlsRow()
    // the transport area is a single controls row
    expect(getComputedStyle(row).display).toBe('flex')

    const sliders = screen
      .getAllByRole('slider')
      .map((thumb) => thumb.closest('[data-slot="slider"]') as HTMLElement)
    expect(sliders).toHaveLength(2)

    expect(getComputedStyle(sliderRoot('Seek video')).width).toBe('100%')

    // the volume slider fills a fixed-width wrapper instead of the row
    const volume = sliderRoot('Video volume')
    const wrapper = volume.parentElement as HTMLElement
    expect(wrapper).not.toBe(row)
    // the shared player volume width is 5rem, which resolves to 80px at the default 16px root font
    expect(getComputedStyle(wrapper).width).toBe('80px')
    expect(getComputedStyle(volume).width).toBe('100%')
  })

  it('keeps labels and disabled states on the bounded controls while volume is unsupported', () => {
    session.snapshot.destinations[0].capabilities = []
    renderOverlay()
    const volume = sliderRoot('Video volume')
    const seek = sliderRoot('Seek video')
    expect(volume).toHaveAttribute('aria-disabled', 'true')
    expect(seek).not.toHaveAttribute('aria-disabled')
    // a destination without volume support still shows a bounded control, not a second full-width bar
    const wrapper = volume.parentElement as HTMLElement
    expect(wrapper).not.toBe(controlsRow())
    expect(getComputedStyle(wrapper).width).toBe('80px')
  })
})

describe('movie overlay close', () => {
  it("asks the session to stop this tab's video and closes once that resolves", async () => {
    // The request also resolves, without a control, while a transfer is uncertain: the
    // coordinator silences the local video and the session keeps its fence.
    request.mockResolvedValueOnce(undefined)
    const onClose = vi.fn()
    renderOverlay(onClose)

    fireEvent.click(screen.getByRole('button', { name: 'Back' }))

    await vi.waitFor(() => expect(onClose).toHaveBeenCalledOnce())
    expect(request).toHaveBeenCalledExactlyOnceWith({
      action: 'stop-local-video',
      incarnationId: 'local',
      videoId: 'video'
    })
    expect(playback.reportError).not.toHaveBeenCalled()
  })

  it('starts a watch party from the movie at its position, and gives way to the party without stopping the video', () => {
    const onClose = vi.fn()
    renderOverlay(onClose)
    const invite = screen.getByRole('button', { name: 'Invite people' })

    fireEvent.click(invite)

    expect(invite).toHaveAttribute('data-kind', 'watch_party')
    expect(JSON.parse((invite as HTMLButtonElement).value)).toEqual({
      current: { type: 'video', id: 'video' },
      position: 3,
    })
    expect(onClose).toHaveBeenCalledOnce()
    expect(request).not.toHaveBeenCalled()
  })

  it('offers no watch party while a title a disc menu started plays', () => {
    render(
      <MoviePlayerOverlay
        title="Fixture movie"
        videoId="video"
        onClose={vi.fn()}
        onDiscMenu={() => true}
      />
    )

    expect(screen.queryByRole('button', { name: 'Invite people' })).toBeNull()
  })

  it('stays open and reports the reason when the stop is refused', async () => {
    const refusal = new Error('Playback revision conflict.')
    request.mockRejectedValueOnce(refusal)
    const onClose = vi.fn()
    renderOverlay(onClose)

    fireEvent.click(screen.getByRole('button', { name: 'Back' }))

    await vi.waitFor(() =>
      expect(playback.reportError).toHaveBeenCalledExactlyOnceWith(refusal)
    )
    expect(onClose).not.toHaveBeenCalled()
  })

  it('gives up a Play that has not started before it asks the session to stop', async () => {
    const steps: string[] = []
    request.mockImplementation(async () => {
      steps.push('stop')
    })
    const onClose = vi.fn()
    render(
      <MoviePlayerOverlay
        title="Fixture movie"
        videoId="video"
        onClose={onClose}
        onLeave={() => steps.push('leave')}
      />
    )

    fireEvent.click(screen.getByRole('button', { name: 'Back' }))

    await vi.waitFor(() => expect(onClose).toHaveBeenCalledOnce())
    expect(steps).toEqual(['leave', 'stop'])
  })

  it('closes without a request while this tab has no playback endpoint', async () => {
    session.endpoint = null
    const onClose = vi.fn()
    renderOverlay(onClose)

    fireEvent.click(screen.getByRole('button', { name: 'Back' }))

    await vi.waitFor(() => expect(onClose).toHaveBeenCalledOnce())
    expect(request).not.toHaveBeenCalled()
  })
})

describe('cinema navigation', () => {
  it('keeps the shortcut for settings from taking the player away', () => {
    const settings = createShortcutDefinitions({} as ShortcutDependencies).find(({ id }) => id === 'navigation.settings')
    expect(settings?.enabled?.()).toBe(true)

    renderOverlay()

    expect(settings?.enabled?.()).toBe(false)
  })

  it('bounds skip and keyboard seeks to source duration', () => {
    renderOverlay()
    fireEvent.click(screen.getByRole('button', { name: 'Back 10 seconds (←)' }))
    expect(request).toHaveBeenLastCalledWith({ action: 'seek', position: 0 })
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'ArrowRight' })
    expect(request).toHaveBeenLastCalledWith({ action: 'seek', position: 13 })
  })

  it('ignores seek shortcuts while a settings panel owns focus', () => {
    renderOverlay()
    fireEvent.click(screen.getByRole('button', { name: 'Settings' }))
    const panel = screen.getByRole('region', { name: 'Settings' })
    fireEvent.keyDown(panel, { key: 'ArrowRight' })
    expect(request).not.toHaveBeenCalled()
    expect(
      screen.getByText(
        'Track and quality controls are unavailable for this playback format.'
      )
    ).toBeVisible()
  })

  it('fades during uninterrupted playback and keeps focused controls visible', () => {
    vi.useFakeTimers()
    renderOverlay()
    const dialog = screen.getByRole('dialog')
    const chrome = Array.from(dialog.querySelectorAll<HTMLElement>('[data-cinema-chrome]'))
    expect(chrome).toHaveLength(2)
    for (const element of chrome) expect(getComputedStyle(element).position).toBe('relative')
    act(() => vi.advanceTimersByTime(3001))
    expect(dialog).toHaveAttribute('data-idle', 'true')
    for (const element of chrome) expect(getComputedStyle(element).position).toBe('absolute')
    fireEvent.focus(screen.getByRole('button', { name: 'Pause' }))
    act(() => vi.advanceTimersByTime(4000))
    expect(dialog).toHaveAttribute('data-idle', 'false')
    for (const element of chrome) expect(getComputedStyle(element).position).toBe('relative')
    vi.useRealTimers()
  })

  it('releases the timeline focus pin when keyboard playback starts from the dialog', () => {
    vi.useFakeTimers()
    session.snapshot.observedState = 'paused'
    const onClose = vi.fn()
    const view = render(<MoviePlayerOverlay title="Fixture movie" videoId="video" onClose={onClose} />)
    const dialog = screen.getByRole('dialog')
    act(() => screen.getByRole('slider', { name: 'Seek video' }).focus())
    act(() => vi.advanceTimersByTime(4000))
    expect(dialog).toHaveAttribute('data-idle', 'false')
    act(() => dialog.focus())
    fireEvent.keyDown(dialog, { key: 'k' })
    expect(request).toHaveBeenLastCalledWith({ action: 'play' })
    session.snapshot.observedState = 'playing'
    view.rerender(<MoviePlayerOverlay title="Fixture movie" videoId="video" onClose={onClose} />)
    act(() => vi.advanceTimersByTime(3001))
    expect(dialog).toHaveAttribute('data-idle', 'true')
  })

  it('names what it presents until it closes', () => {
    playback.publish.mockClear()
    const view = render(<MoviePlayerOverlay title="Fixture movie" videoId="video" artwork="/api/backdrop" onClose={vi.fn()} />)
    expect(playback.publish).toHaveBeenLastCalledWith({ presented: { videoId: 'video', title: 'Fixture movie', artwork: '/api/backdrop' } })

    view.unmount()
    expect(playback.publish).toHaveBeenLastCalledWith({ presented: null })
  })

  it('reports fullscreen rejection', async () => {
    renderOverlay()
    const reason = new Error('Fullscreen was denied.')
    document.documentElement.requestFullscreen = vi
      .fn()
      .mockRejectedValue(reason)
    fireEvent.click(screen.getByRole('button', { name: 'Fullscreen (F)' }))
    await vi.waitFor(() =>
      expect(playback.reportError).toHaveBeenCalledWith(reason)
    )
  })

  it('returns the persistent host to its parking element', () => {
    const parking = document.createElement('div')
    playback.host = document.createElement('div')
    parking.appendChild(playback.host)
    const view = render(
      <MoviePlayerOverlay
        title="Fixture movie"
        videoId="video"
        onClose={vi.fn()}
      />
    )
    expect(parking).not.toContainElement(playback.host)
    view.unmount()
    expect(parking).toContainElement(playback.host)
  })
})


describe('video resume choice', () => {
  it('restarts from zero with the keyboard and dismisses the resume control after success', async () => {
    const user = userEvent.setup()
    renderOverlay(vi.fn(), 83)
    const startOver = screen.getByRole('button', { name: 'Start Over' })
    startOver.focus()
    await user.keyboard('{Enter}')
    expect(request).toHaveBeenCalledExactlyOnceWith({ action: 'seek', position: 0 })
    expect(screen.queryByRole('button', { name: 'Start Over' })).not.toBeInTheDocument()
  })

  it('shows the restart from zero at once while this tab plays, and not for a remote destination', async () => {
    const user = userEvent.setup()
    request.mockReturnValue(new Promise(() => {}))
    renderOverlay(vi.fn(), 83)
    await user.click(screen.getByRole('button', { name: 'Start Over' }))
    expect(playback.beginWaiting).toHaveBeenCalledExactlyOnceWith('skip', 0)
    expect(playback.waiting).toMatchObject({ cause: 'skip', target: 0, joined: false })
    cleanup()

    playback.beginWaiting.mockClear()
    session.snapshot.activeIncarnationId = 'remote'
    renderOverlay(vi.fn(), 83)
    await user.click(screen.getByRole('button', { name: 'Start Over' }))
    expect(playback.beginWaiting).not.toHaveBeenCalled()
  })

  it('dismisses the resume notice without changing playback', async () => {
    const user = userEvent.setup()
    renderOverlay(vi.fn(), 83)
    await user.click(screen.getByRole('button', { name: 'Dismiss resume notice' }))
    expect(request).not.toHaveBeenCalled()
    expect(screen.queryByRole('button', { name: 'Start Over' })).not.toBeInTheDocument()
  })

  it('keeps the resume choice when the seek is refused', async () => {
    const user = userEvent.setup()
    request.mockRejectedValueOnce(new Error('Seek refused'))
    renderOverlay(vi.fn(), 83)
    await user.click(screen.getByRole('button', { name: 'Start Over' }))
    expect(screen.getByRole('button', { name: 'Start Over' })).toBeInTheDocument()
    expect(playback.reportError).toHaveBeenCalledWith(expect.objectContaining({ message: 'Seek refused' }))
  })
})


describe('Skip Intro control', () => {
  it('seeks to the exact end with a keyboard-operable button while paused', async () => {
    session.snapshot.observedState = 'paused'
    intros.data = [{ episodePublicId: 'episode', type: 'intro', start: 490, end: 580 }]
    playback.currentTime = 500
    playback.duration = 1800
    renderOverlay()
    const button = screen.getByRole('button', { name: 'Skip Intro' })
    button.focus()
    await userEvent.keyboard('{Enter}')
    expect(request).toHaveBeenCalledWith({
      action: 'seek-intro',
      position: 580,
      expected: {
        videoId: 'video',
        viewing: null,
        destinationId: 'destination',
        incarnationId: session.snapshot.activeIncarnationId
      }
    })
    expect(request).not.toHaveBeenCalledWith({ action: 'play' })
  })

  it('moves the time to the intro end at the click while this tab plays, before the session answers', async () => {
    intros.data = [{ episodePublicId: 'episode', type: 'intro', start: 0, end: 90 }]
    request.mockReturnValue(new Promise(() => {}))
    renderOverlay()

    await userEvent.click(screen.getByRole('button', { name: 'Skip Intro' }))

    expect(playback.beginWaiting).toHaveBeenCalledExactlyOnceWith('skip', 90)
    expect(playback.waiting).toMatchObject({ cause: 'skip', target: 90, joined: false })
    expect(screen.getByText(/^1:30 \/ 3:00/)).toBeInTheDocument()
  })

  it('ends the wait of a Skip Intro the session refused before sending it, without an error', async () => {
    intros.data = [{ episodePublicId: 'episode', type: 'intro', start: 0, end: 90 }]
    request.mockRejectedValue(new PlaybackIntentRefused('The intro source or destination has changed.'))
    renderOverlay()

    await userEvent.click(screen.getByRole('button', { name: 'Skip Intro' }))

    await waitFor(() => expect(playback.abandonWaiting).toHaveBeenCalledOnce())
    expect(playback.waiting).toBeNull()
    expect(playback.reportError).not.toHaveBeenCalled()
  })

  it('allows a manual skip on the selected remote destination', async () => {
    intros.data = [{ episodePublicId: 'episode', type: 'intro', start: 490, end: 580 }]
    session.snapshot.activeIncarnationId = 'remote'
    session.snapshot.position = 500
    render(
      <MoviePlayerOverlay
        title="Remote episode"
        videoId="video"
        sourceDuration={1800}
        onClose={vi.fn()}
      />
    )
    await userEvent.click(screen.getByRole('button', { name: 'Skip Intro' }))
    expect(request).toHaveBeenCalledWith({
      action: 'seek-intro',
      position: 580,
      expected: {
        videoId: 'video',
        viewing: null,
        destinationId: 'destination',
        incarnationId: session.snapshot.activeIncarnationId
      }
    })
  })

  it('keeps a newly entered intro reachable after the playback controls became idle', () => {
    vi.useFakeTimers()
    intros.data = [{ episodePublicId: 'episode', type: 'intro', start: 14, end: 23 }]
    const overlay = (
      <MoviePlayerOverlay title="Episode" videoId="video" onClose={vi.fn()} />
    )
    const view = render(overlay)
    act(() => vi.advanceTimersByTime(3001))
    expect(screen.getByRole('dialog')).toHaveAttribute('data-idle', 'true')
    playback.currentTime = 14
    view.rerender(<MoviePlayerOverlay title="Episode" videoId="video" onClose={vi.fn()} />)
    expect(screen.getByRole('dialog')).toHaveAttribute('data-idle', 'false')
    expect(screen.getByRole('button', { name: 'Skip Intro' })).toBeEnabled()
    playback.currentTime = 23
    view.rerender(<MoviePlayerOverlay title="Episode" videoId="video" onClose={vi.fn()} />)
    expect(screen.getByRole('dialog')).toHaveAttribute('data-idle', 'true')
  })

  it('hides at the exclusive end and disables during a pending local seek', () => {
    intros.data = [{ episodePublicId: 'episode', type: 'intro', start: 1, end: 10 }]
    playback.currentTime = 10
    renderOverlay()
    expect(screen.queryByRole('button', { name: 'Skip Intro' })).not.toBeInTheDocument()
    cleanup()
    playback.currentTime = 3
    playback.pendingSeekPosition = 10
    renderOverlay()
    expect(screen.getByRole('button', { name: 'Skip Intro' })).toBeDisabled()
  })
})

it('announces the cancellable offer and follows an acknowledged same-file episode', async () => {
  const user = userEvent.setup()
  session.snapshot.media.viewing = { titleKind: 'episode', titleId: 'source-episode' }
  session.snapshot.viewing = { generation: 'one', previousGeneration: null, cancelled: false }
  const cancel = vi.fn()
  playback.episodeCountdown = { generation: 'one', title: 'Following episode', seconds: 10, cancel }
  const overlay = <MoviePlayerOverlay title="Starting episode" videoId="video" onClose={vi.fn()} />
  const view = render(overlay)

  const offer = screen.getByRole('group', { name: 'Next episode' })
  expect(offer).toHaveTextContent('Up next: Following episode')
  expect(offer).toHaveTextContent('Starts in 10s')
  offer.querySelector('button')?.focus()
  await user.keyboard('{Enter}')
  expect(cancel).toHaveBeenCalledOnce()

  session.snapshot.media.viewing = { titleKind: 'episode', titleId: 'target-episode' }
  session.snapshot.viewing = { generation: 'two', previousGeneration: 'one', cancelled: false }
  nextEpisode.data = { data: { name: 'Following episode', videos: [] } }
  view.rerender(<MoviePlayerOverlay title="Starting episode" videoId="video" onClose={vi.fn()} />)

  expect(screen.getByRole('dialog', { name: 'Following episode' })).toBeVisible()
  expect(screen.queryByRole('group', { name: 'Next episode' })).not.toBeInTheDocument()
})

describe('waiting screen', () => {
  /** Eighteen frames, ten seconds apart, six to a row: the preview of the 180 s fixture video. */
  function withPreview() {
    information.data = {
      chapters: [],
      preview: { state: 'ready', url: null, interval: 10, width: 160, height: 90, columns: 6, count: 18 }
    }
    information.previewUrl = 'blob:timeline-preview'
  }

  function skipTo(target: number, startedAt = performance.now()): PlaybackWaiting {
    return { cause: 'skip', target, stage: null, startedAt, request: 1, joined: true, skipped: false, generation: 0, picture: null }
  }

  it('moves the time and the preview frame at an arrow press, before the session control answers', () => {
    withPreview()
    request.mockReturnValue(new Promise(() => {}))
    renderOverlay()
    expect(screen.getByText(/^0:03 \/ 3:00/)).toBeInTheDocument()

    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'ArrowRight' })

    expect(request).toHaveBeenLastCalledWith({ action: 'seek', position: 13 })
    expect(screen.getByText(/^0:13 \/ 3:00/)).toBeInTheDocument()
    expect(screen.getByRole('slider', { name: 'Seek video' })).toHaveAttribute('aria-valuetext', '0:13 of 3:00')
    // 13 s is the second frame of the first row.
    const frame = screen.getByRole('dialog').querySelector('svg image')
    expect(frame).toHaveAttribute('href', 'blob:timeline-preview')
    expect(frame).toHaveAttribute('x', '-160')
    expect(frame).toHaveAttribute('y', '0')
  })

  it('steps on from the target of a skip still in progress', () => {
    request.mockReturnValue(new Promise(() => {}))
    renderOverlay()

    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'ArrowRight' })
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'ArrowRight' })

    expect(request).toHaveBeenLastCalledWith({ action: 'seek', position: 23 })
    expect(screen.getByText(/^0:23 \/ 3:00/)).toBeInTheDocument()
  })

  it('pauses at a press during a wait, while the waiting player reports itself paused', () => {
    session.snapshot.observedState = 'paused'
    playback.waiting = skipTo(60)
    renderOverlay()

    expect(screen.getByRole('button', { name: 'Pause' })).toBeInTheDocument()
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'k' })

    expect(request).toHaveBeenLastCalledWith({ action: 'pause' })
  })

  it.each([
    { player: 'playing', observed: 'paused', desired: 'playing', offers: 'Pause' },
    { player: 'paused', observed: 'playing', desired: 'playing', offers: 'Play' },
    { player: 'loaded', observed: 'paused', desired: 'playing', offers: 'Pause' },
    { player: 'preparing', observed: 'playing', desired: 'paused', offers: 'Play' },
    { player: 'error', observed: 'paused', desired: 'playing', offers: 'Play' },
  ])('offers $offers for a $player player of this tab that the session observes as $observed', ({ player, observed, desired, offers }) => {
    playback.state = player
    session.snapshot.observedState = observed
    session.snapshot.desiredState = desired
    renderOverlay()

    fireEvent.click(screen.getByRole('button', { name: offers }))

    expect(request).toHaveBeenLastCalledWith({ action: offers.toLowerCase() })
  })

  it.each([
    { of: 'another destination', active: 'remote', video: 'video' },
    { of: 'another video', active: 'local', video: 'earlier' },
  ])('follows the session while the player of this tab stands for $of', ({ active, video }) => {
    playback.state = 'paused'
    playback.videoId = video
    session.snapshot.activeIncarnationId = active
    renderOverlay()

    expect(screen.getByRole('button', { name: 'Pause' })).toBeInTheDocument()
  })

  it('keeps the time at the position of a change while the element empties for the new source', () => {
    playback.currentTime = 24
    playback.waiting = {
      cause: 'change', change: 'quality', target: 39, stage: null, startedAt: performance.now(),
      request: 1, joined: true, skipped: false, generation: null, picture: null
    }
    renderOverlay()

    expect(screen.getByText(/^0:39 \/ 3:00/)).toBeInTheDocument()
  })

  it('keeps the controls up during a wait and lets them fade once it ends', () => {
    vi.useFakeTimers()
    playback.waiting = skipTo(60)
    const view = render(<MoviePlayerOverlay title="Fixture movie" videoId="video" onClose={vi.fn()} />)
    const dialog = screen.getByRole('dialog')

    act(() => vi.advanceTimersByTime(4000))
    expect(dialog).toHaveAttribute('data-idle', 'false')

    playback.waiting = null
    view.rerender(<MoviePlayerOverlay title="Fixture movie" videoId="video" onClose={vi.fn()} />)
    act(() => vi.advanceTimersByTime(3001))
    expect(dialog).toHaveAttribute('data-idle', 'true')
  })

  it('shows no waiting screen for a remote destination, which keeps its status line', () => {
    withPreview()
    session.snapshot.activeIncarnationId = 'remote'
    session.snapshot.destinations.push({ ...session.snapshot.destinations[0], incarnationId: 'remote', available: true })
    render(<MoviePlayerOverlay title="Fixture movie" videoId="video" sourceDuration={180} onClose={vi.fn()} />)

    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'ArrowRight' })

    expect(request).toHaveBeenLastCalledWith({ action: 'seek', position: 13 })
    expect(playback.waiting).toBeNull()
    expect(screen.getByRole('status')).toHaveTextContent('Playing on the selected destination')
    expect(screen.getByRole('dialog').querySelector('svg image')).toBeNull()
  })

  it('says once that the device which has the film does not answer, and offers to play here', () => {
    playback.error = UNCONFIRMED_PLAYBACK_REFUSAL
    session.snapshot.activeIncarnationId = 'remote'
    session.snapshot.destinations.push({ ...session.snapshot.destinations[0], incarnationId: 'remote', available: false })
    renderOverlay()

    expect(screen.getByRole('status', { name: 'Playback on another device' })).toHaveTextContent('does not answer. It may still be playing.')
    expect(screen.getByRole('button', { name: 'Play here anyway' })).toBeInTheDocument()
    expect(screen.queryByRole('alert')).toBeNull()
  })

  it('shows the waiting screen while the session transfers playback to this tab', () => {
    withPreview()
    session.snapshot.activeIncarnationId = 'remote'
    session.snapshot.transfer = { targetIncarnationId: 'local' }
    playback.waiting = { ...skipTo(60), cause: 'start' }
    renderOverlay()

    // 60 s is the first frame of the second row.
    const frame = screen.getByRole('dialog').querySelector('svg image')
    expect(frame).toHaveAttribute('x', '0')
    expect(frame).toHaveAttribute('y', '-90')
    expect(screen.queryByText(/selected destination|Preparing video playback/)).not.toBeInTheDocument()
  })

  it('skips from the resume position, and adds up skips, while the film still starts', () => {
    session.snapshot.activeIncarnationId = null
    session.snapshot.position = 10
    playback.duration = 0
    playback.waiting = requestWait(null, 'start', 10, 0)
    const overlay = () => <MoviePlayerOverlay title="Fixture movie" videoId="video" sourceDuration={180} onClose={vi.fn()} />
    const view = render(overlay())
    const forward = () => fireEvent.click(screen.getByRole('button', { name: 'Forward 10 seconds (→)' }))

    forward()
    expect(request).toHaveBeenLastCalledWith({ action: 'seek', position: 20 })
    view.rerender(overlay())
    forward()

    expect(request).toHaveBeenLastCalledWith({ action: 'seek', position: 30 })
  })

  it('never takes a duration that is not known yet for the end of the film', () => {
    playback.duration = 0
    render(<MoviePlayerOverlay title="Fixture movie" videoId="video" onClose={vi.fn()} />)

    fireEvent.click(screen.getByRole('button', { name: 'Forward 10 seconds (→)' }))

    expect(request).toHaveBeenLastCalledWith({ action: 'seek', position: 13 })
  })

  it('opens a Play on the title artwork before the session names a destination', () => {
    session.snapshot.activeIncarnationId = null
    playback.waiting = { ...skipTo(0), cause: 'start', target: null, joined: false }
    render(
      <MoviePlayerOverlay
        title="Fixture movie"
        videoId="video"
        artwork="/api/movies/movie/backdrop"
        onClose={vi.fn()}
      />
    )

    expect(screen.getByRole('dialog').querySelector('img')).toHaveAttribute('src', 'blob:/api/movies/movie/backdrop')
    expect(screen.queryByText('Preparing video playback…')).not.toBeInTheDocument()
  })

  /** Plays the first episode, then follows the session to the episode it advanced to, which starts from 0. */
  function advanceToNextEpisode(stillUrl: string | null) {
    session.snapshot.media.viewing = { titleKind: 'episode', titleId: 'source-episode' }
    session.snapshot.viewing = { generation: 'one', previousGeneration: null, cancelled: false }
    const overlay = () => (
      <MoviePlayerOverlay
        title="Starting episode"
        videoId="video"
        artwork="/api/tv/episodes/source-episode/still"
        onClose={vi.fn()}
      />
    )
    const view = render(overlay())

    session.snapshot.media.viewing = { titleKind: 'episode', titleId: 'target-episode' }
    session.snapshot.viewing = { generation: 'two', previousGeneration: 'one', cancelled: false }
    nextEpisode.data = { data: { name: 'Following episode', videos: [], stillUrl } }
    playback.waiting = { ...skipTo(0), cause: 'start' }
    view.rerender(overlay())
  }

  it('opens an episode the player advanced to on that episode\'s still', () => {
    advanceToNextEpisode('/api/tv/episodes/target-episode/still')

    expect(screen.getByRole('dialog', { name: 'Following episode' }).querySelector('img'))
      .toHaveAttribute('src', 'blob:/api/tv/episodes/target-episode/still')
  })

  it('opens an advanced episode without a still on black, not on the first episode\'s artwork', () => {
    advanceToNextEpisode(null)

    expect(screen.getByRole('dialog', { name: 'Following episode' }).querySelector('img')).toBeNull()
  })

  it('shows no waiting screen in a tab that cannot play', () => {
    session.endpoint = null
    session.snapshot.activeIncarnationId = null
    playback.waiting = { ...skipTo(0), cause: 'start', target: null, joined: false }
    renderOverlay()

    expect(screen.getByRole('status')).toHaveTextContent('Playing on the selected destination')
  })

  it('replaces a long wait with the error and its line is not announced after it', () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'performance'] })
    vi.advanceTimersByTime(60000)
    playback.waiting = skipTo(60, performance.now() - 31000)
    const view = render(<MoviePlayerOverlay title="Fixture movie" videoId="video" onClose={vi.fn()} />)
    expect(screen.getByRole('status')).toHaveTextContent('This is taking longer than usual…')

    playback.error = 'The video could not be prepared from 1:00.'
    view.rerender(<MoviePlayerOverlay title="Fixture movie" videoId="video" onClose={vi.fn()} />)

    expect(screen.getByRole('alert')).toHaveTextContent('The video could not be prepared from 1:00.')
    expect(screen.queryByText('This is taking longer than usual…')).not.toBeInTheDocument()
    expect(screen.queryByRole('status')).not.toBeInTheDocument()
  })
})

describe('Retry after a playback failure', () => {
  const overlay = () => <MoviePlayerOverlay title="Fixture movie" videoId="video" onClose={vi.fn()} />

  /** Plays at the given position, then fails there with the given message. */
  function failAt(position: number, message: string, state = 'error') {
    session.snapshot.media.viewing = { titleKind: 'movie', titleId: 'title' }
    playback.currentTime = position
    const view = render(overlay())
    playback.error = message
    playback.state = state
    playback.currentTime = 0
    view.rerender(overlay())
  }

  /** The next load stays pending until the returned function rejects it. */
  function pendingLoad(): (reason: unknown) => void {
    let fail: (reason: unknown) => void = () => {}
    loadVideo.mockReturnValue(new Promise<void>((_, reject) => {
      fail = reject
    }))
    return fail
  }

  it('starts the failed title again at the position the viewer last saw, behind a start wait', async () => {
    failAt(750, 'Playback of this video was cancelled.')

    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))

    expect(playback.dismissError).toHaveBeenCalledWith('Playback of this video was cancelled.')
    expect(playback.waiting).toMatchObject({ cause: 'start', target: 750 })
    expect(loadVideo).toHaveBeenCalledWith(
      { titleKind: 'movie', titleId: 'title', videoId: 'video', startSeconds: 750 },
      { abandon: expect.any(AbortSignal) }
    )
  })

  it('ends the start wait and reports the reason when the load of a Retry fails', async () => {
    const failure = new Error('Playback could not start.')
    const failLoad = pendingLoad()
    failAt(750, 'This video could not be played.')

    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))
    const wait = playback.waiting
    failLoad(failure)

    await waitFor(() => expect(playback.reportError).toHaveBeenCalledExactlyOnceWith(failure))
    expect(playback.abandonWaiting).toHaveBeenCalledExactlyOnceWith(wait?.startedAt)
    expect(playback.waiting).toBeNull()
  })

  it('neither ends a wait nor reports an error when the load of a Retry fails after the viewer left', async () => {
    const failLoad = pendingLoad()
    failAt(750, 'This video could not be played.')

    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))
    await userEvent.click(screen.getByRole('button', { name: 'Back' }))
    const load = loadVideo.mock.results[0].value as Promise<void>
    failLoad(new Error('Playback could not start.'))
    // Rejection reactions run in the order they were attached, so the overlay's handler has run
    // once this one has.
    await load.catch(() => undefined)

    expect(playback.abandonWaiting).not.toHaveBeenCalled()
    expect(playback.reportError).not.toHaveBeenCalled()
  })

  it('offers no Retry for an error the player did not fail with', () => {
    failAt(750, 'Fullscreen is unavailable in this browser.', 'playing')

    expect(screen.getByRole('alert')).toHaveTextContent('Fullscreen is unavailable in this browser.')
    expect(screen.queryByRole('button', { name: 'Retry' })).toBeNull()
  })

  it('gives up the load of a Retry once the viewer leaves the player', async () => {
    failAt(750, 'This video could not be played.')

    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))
    await userEvent.click(screen.getByRole('button', { name: 'Back' }))

    const [, options] = loadVideo.mock.calls[0] as [unknown, { abandon: AbortSignal }]
    expect(options.abandon.aborted).toBe(true)
  })
})
