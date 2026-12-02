import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { useState } from 'react'
import { act, fireEvent, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { ViewingRows } from '../ViewingRows'
import type { ViewingRowResource } from '@/shared/api-client/gen/endpoints'

const mocks = vi.hoisted(() => ({
  resume: vi.fn(),
  next: vi.fn(),
  play: vi.fn(),
  member: 'member-one',
  local: true,
  titleId: 'episode-one',
  titleKind: 'episode',
  videoId: 'edition-two',
  overlayInstances: 0,
  previousGeneration: null as string | null,
  generation: 'viewing-one',
}))

vi.mock('@/features/auth/stores/auth-store', () => ({
  useAuthStore: (selector: (state: unknown) => unknown) => selector({
    user: { publicId: mocks.member },
  }),
}))
vi.mock('@/shared/api-client/gen/endpoints', () => ({
  getContinueWatching: mocks.resume,
  getUpNext: mocks.next,
}))
vi.mock('../../services/video-playback', () => ({ requestVideoPlayback: mocks.play }))
vi.mock('../VideoArtwork', () => ({ VideoArtwork: () => <span /> }))
vi.mock('@/features/session/hooks/use-playback-session', () => ({
  usePlaybackSession: () => ({
    snapshot: {
      activeIncarnationId: mocks.local ? 'local-runner' : 'remote-runner',
      media: {
        kind: 'video',
        publicId: mocks.videoId,
        viewing: { titleKind: mocks.titleKind, titleId: mocks.titleId },
      },
      viewing: { generation: mocks.generation, previousGeneration: mocks.previousGeneration },
    },
    endpoint: { incarnationId: 'local-runner' },
    connected: true,
  }),
}))
vi.mock('../MoviePlayerOverlay', () => ({
  MoviePlayerOverlay: ({ title, onClose }: { title: string; onClose: () => void }) => {
    const [instance] = useState(() => ++mocks.overlayInstances)
    return (
      <div role="dialog" aria-label={title} data-instance={instance}>
        <button onClick={onClose}>Close player</button>
      </div>
    )
  },
}))

const episode = {
  titleKind: 'episode' as const,
  titleId: 'episode-one',
  videoId: 'edition-two',
  title: 'Arrival',
  seriesTitle: 'Voyage',
  seasonNumber: 2,
  episodeNumber: 1,
  positionSeconds: 720,
  lastPlayedAt: '2026-11-28T10:00:00Z',
  expiresAt: null,
  posterUrl: null,
}

function response(items: ViewingRowResource[] = [episode], nextOffset: number | null = null, expiresAt: string | null = null) {
  return { data: { items, nextOffset, expiresAt } }
}

function mount(kind: 'movie' | 'episode' = 'episode') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const result = render(
    <QueryClientProvider client={client}>
      <ViewingRows kind={kind} />
    </QueryClientProvider>
  )
  return { ...result, client }
}

beforeEach(() => {
  vi.clearAllMocks()
  mocks.member = 'member-one'
  mocks.local = true
  mocks.titleId = 'episode-one'
  mocks.titleKind = 'episode'
  mocks.videoId = 'edition-two'
  mocks.overlayInstances = 0
  mocks.previousGeneration = null
  mocks.generation = 'viewing-one'
  mocks.resume.mockResolvedValue(response())
  mocks.next.mockResolvedValue(response([]))
  mocks.play.mockResolvedValue(undefined)
})

afterEach(() => {
  vi.useRealTimers()
})

describe('personal viewing rows', () => {
  it('opens the returned edition and logical episode at its saved cursor by keyboard', async () => {
    const user = userEvent.setup()
    mount()
    const resume = await screen.findByRole('button', { name: 'Resume Voyage: Arrival' })
    expect(screen.getByText('S02 E01')).toBeVisible()
    expect(screen.getByText('Resume at 12:00')).toBeVisible()
    resume.focus()
    await user.keyboard('{Enter}')
    expect(mocks.play).toHaveBeenCalledWith({
      titleKind: 'episode',
      titleId: 'episode-one',
      videoId: 'edition-two',
      startSeconds: 720,
    }, { preferLocalWhenStopped: true, abandon: expect.any(AbortSignal) })
    expect(await screen.findByRole('dialog', { name: 'Arrival' })).toBeVisible()
    await user.click(screen.getByRole('button', { name: 'Close player' }))
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('gives up a resume that has not started once the page with its row is left', async () => {
    const user = userEvent.setup()
    mocks.play.mockReturnValue(new Promise<void>(() => {}))
    const { unmount } = mount()
    await user.click(await screen.findByRole('button', { name: 'Resume Voyage: Arrival' }))
    const [, options] = mocks.play.mock.calls[0] as [unknown, { abandon: AbortSignal }]
    expect(options.abandon.aborted).toBe(false)

    unmount()

    expect(options.abandon.aborted).toBe(true)
  })

  it('opens the movie player by keyboard and retains it when its row changes', async () => {
    mocks.titleKind = 'movie'
    mocks.resume.mockResolvedValue(response([{ ...episode, titleKind: 'movie', seriesTitle: null }]))
    const user = userEvent.setup()
    const { client } = mount('movie')
    const resume = await screen.findByRole('button', { name: 'Resume Arrival' })
    resume.focus()
    await user.keyboard('{Enter}')
    expect(await screen.findByRole('dialog', { name: 'Arrival' })).toBeVisible()
    mocks.resume.mockResolvedValue(response([]))
    await act(async () => { await client.invalidateQueries() })
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Resume Arrival' })).toBeNull())
    expect(screen.getByRole('dialog', { name: 'Arrival' })).toBeVisible()
  })

  it('keeps the local overlay closed when another destination owns playback', async () => {
    mocks.local = false
    mount()
    await userEvent.click(await screen.findByRole('button', { name: 'Resume Voyage: Arrival' }))
    expect(mocks.play).toHaveBeenCalledOnce()
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('does not reopen the old overlay after a transfer away and back', async () => {
    const { rerender, client } = mount()
    await userEvent.click(await screen.findByRole('button', { name: 'Resume Voyage: Arrival' }))
    await screen.findByRole('dialog', { name: 'Arrival' })
    const update = () => rerender(
      <QueryClientProvider client={client}><ViewingRows kind="episode" /></QueryClientProvider>
    )
    mocks.local = false
    update()
    expect(screen.queryByRole('dialog')).toBeNull()
    mocks.local = true
    update()
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('does not retain the row overlay after an unrelated explicit local load', async () => {
    const { rerender, client } = mount()
    await userEvent.click(await screen.findByRole('button', { name: 'Resume Voyage: Arrival' }))
    await screen.findByRole('dialog', { name: 'Arrival' })
    mocks.titleId = 'unrelated-episode'
    mocks.videoId = 'another-file'
    rerender(<QueryClientProvider client={client}><ViewingRows kind="episode" /></QueryClientProvider>)
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('starts a fresh overlay for an explicitly selected episode in the same file', async () => {
    mocks.resume.mockResolvedValue(response([
      episode,
      { ...episode, titleId: 'episode-two', title: 'Departure' },
    ]))
    mount()
    await userEvent.click(await screen.findByRole('button', { name: 'Resume Voyage: Arrival' }))
    const instance = (await screen.findByRole('dialog', { name: 'Arrival' })).getAttribute('data-instance')
    mocks.titleId = 'episode-two'
    await userEvent.click(screen.getByRole('button', { name: 'Resume Voyage: Departure' }))
    expect(await screen.findByRole('dialog', { name: 'Departure' })).not.toHaveAttribute('data-instance', instance)
  })

  it('keeps the existing overlay through an acknowledged local autoplay transition', async () => {
    const { rerender, client } = mount()
    await userEvent.click(await screen.findByRole('button', { name: 'Resume Voyage: Arrival' }))
    const instance = (await screen.findByRole('dialog', { name: 'Arrival' })).getAttribute('data-instance')
    mocks.titleId = 'episode-two'
    mocks.videoId = 'successor-file'
    mocks.previousGeneration = 'viewing-one'
    mocks.generation = 'viewing-two'
    rerender(<QueryClientProvider client={client}><ViewingRows kind="episode" /></QueryClientProvider>)
    expect(screen.getByRole('dialog')).toHaveAttribute('data-instance', instance)
  })

  it('dismisses an advanced overlay when an explicit load returns to its original episode', async () => {
    const { rerender, client } = mount()
    await userEvent.click(await screen.findByRole('button', { name: 'Resume Voyage: Arrival' }))
    await screen.findByRole('dialog', { name: 'Arrival' })
    const update = () => rerender(
      <QueryClientProvider client={client}><ViewingRows kind="episode" /></QueryClientProvider>
    )
    mocks.titleId = 'episode-two'
    mocks.videoId = 'successor-file'
    mocks.generation = 'viewing-two'
    mocks.previousGeneration = 'viewing-one'
    update()
    expect(screen.getByRole('dialog')).toBeVisible()
    mocks.titleId = 'episode-one'
    mocks.videoId = 'edition-two'
    mocks.generation = 'viewing-three'
    mocks.previousGeneration = null
    update()
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('uses member-specific keys and movie filtering without fetching Up Next', async () => {
    const view = mount('movie')
    await screen.findByRole('button', { name: 'Resume Voyage: Arrival' })
    expect(mocks.resume).toHaveBeenCalledWith(
      { kind: 'movie', offset: 0, limit: 20 },
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    )
    expect(mocks.next).not.toHaveBeenCalled()
    const keys = view.client.getQueryCache().getAll().map(query => query.queryKey)
    expect(keys).toEqual([[
      '/api/user/continue-watching', { kind: 'movie', limit: 20 }, 'member-one',
    ]])
  })

  it('loads the next page without losing the available resumes', async () => {
    mocks.resume.mockImplementation(({ offset }: { offset: number }) => Promise.resolve(
      offset === 0
        ? response([episode], 20)
        : response([{ ...episode, titleId: 'episode-two', title: 'Departure' }]),
    ))
    mount()
    await userEvent.click(await screen.findByRole('button', { name: 'Show more Continue Watching' }))
    expect(await screen.findByRole('button', { name: 'Resume Voyage: Departure' })).toBeVisible()
    expect(screen.getByRole('button', { name: 'Resume Voyage: Arrival' })).toBeVisible()
  })

  it('retries a failed row and reports a rejected playback request', async () => {
    mocks.resume.mockRejectedValueOnce(new Error('offline'))
    mocks.play.mockRejectedValueOnce(new Error('not playable'))
    mount()
    await userEvent.click(await screen.findByRole('button', { name: 'Retry Continue Watching' }))
    await userEvent.click(await screen.findByRole('button', { name: 'Resume Voyage: Arrival' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Unable to start playback')
  })

  it('refreshes a visible row at its expiry boundary and after returning to the tab', async () => {
    vi.useFakeTimers()
    const expiry = new Date(Date.now() + 1000).toISOString()
    mocks.next.mockResolvedValueOnce(response([{ ...episode, positionSeconds: 0 }], null, expiry))
    mount()
    await act(async () => { await vi.advanceTimersByTimeAsync(0) })
    expect(screen.getByRole('button', { name: 'Play Voyage: Arrival' })).toBeVisible()
    await act(async () => { await vi.advanceTimersByTimeAsync(1001) })
    vi.useRealTimers()
    await waitFor(() => expect(mocks.next).toHaveBeenCalledTimes(2))
    fireEvent(document, new Event('visibilitychange'))
    await waitFor(() => expect(mocks.next).toHaveBeenCalledTimes(3))
  })
})
