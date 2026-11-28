import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, fireEvent, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { ViewingRows } from '../ViewingRows'

const mocks = vi.hoisted(() => ({
  resume: vi.fn(),
  next: vi.fn(),
  play: vi.fn(),
  member: 'member-one',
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

const episode = {
  titleKind: 'episode',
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

function response(items = [episode], nextOffset: number | null = null, expiresAt: string | null = null) {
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
    })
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
