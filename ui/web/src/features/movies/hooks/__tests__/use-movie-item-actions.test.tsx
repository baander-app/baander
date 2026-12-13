import type { PropsWithChildren } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, cleanup, renderHook, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { synchronizeOwnership } from '@/shared/live/ownership'
import { useMovieItemActions } from '../use-movie-item-actions'

const { get, put, remove, partyEntries } = vi.hoisted(() => ({
  get: vi.fn(),
  put: vi.fn(),
  remove: vi.fn(),
  partyEntries: vi.fn(),
}))

// The party entries have their own tests; here they only show which video the movie's menu hands over.
vi.mock('@/features/party/hooks/use-party-item-actions', () => ({ usePartyItemActions: () => partyEntries }))
vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get, put, delete: remove },
}))
vi.mock('@/features/catalog/components/use-video-watched', () => ({
  useVideoWatched: () => ({ actions: () => [] }),
}))

beforeEach(() => {
  vi.clearAllMocks()
  partyEntries.mockImplementation((item: { id: string }) => [{ label: `Party with ${item.id}`, run: vi.fn() }])
  synchronizeOwnership('movie-member')
})
afterEach(() => {
  cleanup()
  synchronizeOwnership(null)
})

describe('movie Love actions', () => {
  it('reads and changes Activity Love while refreshing member movie views', async () => {
    let loved = false
    get.mockImplementation(async () => ({ data: { data: { movie: loved } } }))
    put.mockImplementation(async () => {
      loved = true
    })
    remove.mockImplementation(async () => {
      loved = false
    })
    const client = new QueryClient({
      defaultOptions: { queries: { retry: false, staleTime: Infinity } },
    })
    client.setQueryData(['/api/user/movies/loved', { page: 1, limit: 24 }, 1], { data: [] })
    client.setQueryData(['/api/activity/loved'], { data: [] })
    client.setQueryData(['/api/activity/history'], { data: [] })

    function Wrapper({ children }: PropsWithChildren) {
      return (
        <QueryClientProvider client={client}>
          <MemoryRouter>{children}</MemoryRouter>
        </QueryClientProvider>
      )
    }

    const hook = renderHook(() => useMovieItemActions({
      movie: { publicId: 'movie', title: 'Night Signal' },
    }), { wrapper: Wrapper })

    expect(get).not.toHaveBeenCalled()
    act(() => hook.result.current.setMenuOpen(true))
    await waitFor(() => {
      const action = hook.result.current.actions.find(item => item.label === 'Add to Favorites')
      expect(action).toMatchObject({ disabled: false })
    })
    expect(get).toHaveBeenCalledWith('/api/user/movies/loved/state', expect.objectContaining({
      params: { movieIds: 'movie' },
    }))

    act(() => hook.result.current.actions.find(action => action.label === 'Add to Favorites')?.run())
    await waitFor(() => {
      expect(hook.result.current.actions.some(action => action.label === 'Remove from Favorites')).toBe(true)
    })
    expect(put).toHaveBeenCalledWith('/api/user/movies/loved/movie')
    expect(client.getQueryState(['/api/user/movies/loved', { page: 1, limit: 24 }, 1])?.isInvalidated).toBe(true)
    expect(client.getQueryState(['/api/activity/loved'])?.isInvalidated).toBe(true)
    expect(client.getQueryState(['/api/activity/history'])?.isInvalidated).toBe(true)

    act(() => hook.result.current.actions.find(action => action.label === 'Remove from Favorites')?.run())
    await waitFor(() => {
      const action = hook.result.current.actions.find(item => item.label === 'Add to Favorites')
      expect(action).toMatchObject({ disabled: false })
    })
    expect(remove).toHaveBeenCalledWith('/api/user/movies/loved/movie')
  })
})

describe('movie party entries', () => {
  function Wrapper({ children }: PropsWithChildren) {
    return (
      <QueryClientProvider client={new QueryClient()}>
        <MemoryRouter>{children}</MemoryRouter>
      </QueryClientProvider>
    )
  }

  it('hands the movie\'s default video to the party entries', () => {
    const hook = renderHook(() => useMovieItemActions({
      movie: { publicId: 'movie', title: 'Night Signal', defaultVideoPublicId: 'videoNightSignal00001' },
    }), { wrapper: Wrapper })

    expect(partyEntries).toHaveBeenCalledWith({ type: 'video', id: 'videoNightSignal00001' })
    expect(hook.result.current.actions.map(action => action.label)).toContain('Party with videoNightSignal00001')
  })

  it('offers no party entries for a movie without a video to play', () => {
    const hook = renderHook(() => useMovieItemActions({
      movie: { publicId: 'movie', title: 'Night Signal', defaultVideoPublicId: null },
    }), { wrapper: Wrapper })

    expect(partyEntries).not.toHaveBeenCalled()
    expect(hook.result.current.actions.some(action => action.label.startsWith('Party with'))).toBe(false)
  })
})
