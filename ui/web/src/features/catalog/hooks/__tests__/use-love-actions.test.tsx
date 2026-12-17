import type { PropsWithChildren } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, cleanup, renderHook, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { synchronizeOwnership } from '@/shared/live/ownership'
import { useLoveActions, type LoveKind } from '../use-love-actions'

const api = vi.hoisted(() => ({
  getSongLoveState: vi.fn(),
  setSongLove: vi.fn(),
  deleteSongLove: vi.fn(),
  getAlbumLoveState: vi.fn(),
  setAlbumLove: vi.fn(),
  deleteAlbumLove: vi.fn(),
  getArtistLoveState: vi.fn(),
  setArtistLove: vi.fn(),
  deleteArtistLove: vi.fn(),
}))
const toasts = vi.hoisted(() => ({ error: vi.fn() }))

vi.mock('@/shared/api-client/gen/endpoints', async importOriginal => ({
  ...await importOriginal<typeof import('@/shared/api-client/gen/endpoints')>(),
  ...api,
}))
vi.mock('sonner', () => ({ toast: toasts }))

const SONG = 'songHarbour0000000001'

let client: QueryClient

function Wrapper({ children }: PropsWithChildren) {
  return <QueryClientProvider client={client}>{children}</QueryClientProvider>
}

function deferred<T>() {
  let resolve!: (value: T) => void
  const promise = new Promise<T>(settle => {
    resolve = settle
  })
  return { promise, resolve }
}

function serveLoves(kind: 'Song' | 'Album' | 'Artist', loved: Set<string>) {
  api[`get${kind}LoveState`].mockImplementation(async (params: Record<string, string>) => {
    const id = Object.values(params)[0]
    return { data: { [id]: loved.has(id) } }
  })
  api[`set${kind}Love`].mockImplementation(async (id: string) => {
    loved.add(id)
  })
  api[`delete${kind}Love`].mockImplementation(async (id: string) => {
    loved.delete(id)
  })
}

beforeEach(() => {
  vi.resetAllMocks()
  client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } })
  synchronizeOwnership('love-member')
})

afterEach(() => {
  cleanup()
  client.clear()
  synchronizeOwnership(null)
})

describe('useLoveActions', () => {
  it('adds a song to Favorites, offers to remove it, and refreshes the love views', async () => {
    serveLoves('Song', new Set())
    client.setQueryData(['/api/user/songs/loved', { page: 1, limit: 48 }], { data: [] })
    client.setQueryData(['/api/user/albums/loved', { page: 1, limit: 48 }], { data: [] })
    client.setQueryData(['/api/activity/history'], { data: [] })
    client.setQueryData(['/api/albums/'], { data: [] })
    const hook = renderHook(() => useLoveActions('song', SONG), { wrapper: Wrapper })

    await waitFor(() => expect(hook.result.current).toMatchObject({ label: 'Add to Favorites', disabled: false }))
    expect(api.getSongLoveState).toHaveBeenCalledOnce()
    expect(api.getSongLoveState).toHaveBeenCalledWith({ songIds: SONG }, expect.anything())

    act(() => hook.result.current.toggle())

    await waitFor(() => expect(hook.result.current).toMatchObject({ label: 'Remove from Favorites', loved: true, disabled: false }))
    expect(api.setSongLove).toHaveBeenCalledWith(SONG)
    expect(client.getQueryState(['/api/user/songs/loved', { page: 1, limit: 48 }])?.isInvalidated).toBe(true)
    expect(client.getQueryState(['/api/user/albums/loved', { page: 1, limit: 48 }])?.isInvalidated).toBe(true)
    expect(client.getQueryState(['/api/activity/history'])?.isInvalidated).toBe(true)
    expect(client.getQueryState(['/api/albums/'])?.isInvalidated).toBe(false)

    act(() => hook.result.current.toggle())

    await waitFor(() => expect(hook.result.current).toMatchObject({ label: 'Add to Favorites', loved: false }))
    expect(api.deleteSongLove).toHaveBeenCalledWith(SONG)
  })

  it('stays disabled until the state has loaded and while a write runs', async () => {
    const state = deferred<{ data: Record<string, boolean> }>()
    const write = deferred<void>()
    api.getSongLoveState.mockReturnValueOnce(state.promise)
    api.setSongLove.mockReturnValueOnce(write.promise)
    const hook = renderHook(() => useLoveActions('song', SONG), { wrapper: Wrapper })

    expect(hook.result.current).toMatchObject({ loved: undefined, disabled: true })

    api.getSongLoveState.mockResolvedValue({ data: { [SONG]: true } })
    state.resolve({ data: { [SONG]: false } })
    await waitFor(() => expect(hook.result.current).toMatchObject({ loved: false, disabled: false }))

    act(() => hook.result.current.toggle())
    await waitFor(() => expect(hook.result.current.disabled).toBe(true))

    write.resolve()
    await waitFor(() => expect(hook.result.current).toMatchObject({ loved: true, disabled: false }))
  })

  it('shares the state and the write between the callers of one item', async () => {
    serveLoves('Album', new Set())
    const write = deferred<void>()
    api.setAlbumLove.mockReturnValueOnce(write.promise)
    const hook = renderHook(() => ({
      menu: useLoveActions('album', 'albumLowTide000000001'),
      header: useLoveActions('album', 'albumLowTide000000001'),
    }), { wrapper: Wrapper })
    await waitFor(() => expect(hook.result.current.header.disabled).toBe(false))

    act(() => hook.result.current.menu.toggle())

    await waitFor(() => expect(hook.result.current.header.disabled).toBe(true))
    api.getAlbumLoveState.mockResolvedValue({ data: { albumLowTide000000001: true } })
    write.resolve()
    await waitFor(() => expect(hook.result.current.header).toMatchObject({ loved: true, disabled: false }))
    expect(api.getAlbumLoveState).toHaveBeenCalledTimes(2)
  })

  it('reports a failed write and keeps the label', async () => {
    serveLoves('Song', new Set())
    api.setSongLove.mockRejectedValueOnce(new Error('Request failed with status code 500'))
    const hook = renderHook(() => useLoveActions('song', SONG), { wrapper: Wrapper })
    await waitFor(() => expect(hook.result.current.disabled).toBe(false))

    act(() => hook.result.current.toggle())

    await waitFor(() => expect(toasts.error).toHaveBeenCalledWith('Could not update Favorites. Try again.'))
    expect(hook.result.current).toMatchObject({ label: 'Add to Favorites', disabled: false })
  })

  it('stays disabled and says so when the state cannot be read', async () => {
    api.getSongLoveState.mockRejectedValue(new Error('Request failed with status code 500'))
    const hook = renderHook(() => useLoveActions('song', SONG), { wrapper: Wrapper })

    await waitFor(() => expect(hook.result.current).toMatchObject({ label: 'Favorite status unavailable', disabled: true }))

    act(() => hook.result.current.toggle())
    expect(api.setSongLove).not.toHaveBeenCalled()
  })

  it.each<[LoveKind, 'Album' | 'Artist', string, string]>([
    ['album', 'Album', 'albumIds', 'albumLowTide000000001'],
    ['artist', 'Artist', 'artistIds', 'artistTheQuays0000001'],
  ])('reads and writes an %s through its own endpoints', async (kind, name, parameter, publicId) => {
    serveLoves(name, new Set([publicId]))
    const hook = renderHook(() => useLoveActions(kind, publicId), { wrapper: Wrapper })

    await waitFor(() => expect(hook.result.current).toMatchObject({ label: 'Remove from Favorites', disabled: false }))
    expect(api[`get${name}LoveState`]).toHaveBeenCalledWith({ [parameter]: publicId }, expect.anything())

    act(() => hook.result.current.toggle())

    await waitFor(() => expect(hook.result.current.label).toBe('Add to Favorites'))
    expect(api[`delete${name}Love`]).toHaveBeenCalledWith(publicId)
    expect(api.getSongLoveState).not.toHaveBeenCalled()
  })
})
