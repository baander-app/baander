import { describe, it, expect, vi, beforeEach } from 'vitest'
import { act, renderHook, waitFor } from '@testing-library/react'
import { useSidebarConfig } from '@/features/layout/hooks/use-sidebar-config'
import { useSidebarStore } from '@/features/layout/stores/sidebar-store'
import { ALL_SCHEMAS } from '@/features/layout/schemas'
import { useLiveOutageStore } from '@/shared/live/outage-store'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: {
    get: vi.fn(),
  },
}))

import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'

const mockedGet = vi.mocked(AXIOS_INSTANCE.get)

beforeEach(() => {
  vi.clearAllMocks()
  useSidebarStore.setState({
    schemas: { ...ALL_SCHEMAS },
    reads: {},
    isEditorOpen: false,
  })
})

describe('use-sidebar-config (extended)', () => {
  it('falls back to static default schema on API error', async () => {
    mockedGet.mockRejectedValueOnce(new Error('Network error'))

    renderHook(() => useSidebarConfig('music'))

    await waitFor(() => {
      const schema = useSidebarStore.getState().schemas.music
      expect(schema).toEqual(ALL_SCHEMAS.music)
    })
  })

  it('falls back to static default schema on empty API response', async () => {
    mockedGet.mockResolvedValueOnce({ data: null })

    renderHook(() => useSidebarConfig('music'))

    await waitFor(() => {
      const schema = useSidebarStore.getState().schemas.music
      expect(schema).toEqual(ALL_SCHEMAS.music)
    })
  })

  it('uses schema from API when available', async () => {
    const customSchema = {
      ...ALL_SCHEMAS.music,
      sections: [ALL_SCHEMAS.music.sections[0]],
    }
    mockedGet.mockResolvedValueOnce({ data: { data: customSchema } })

    renderHook(() => useSidebarConfig('music'))

    await waitFor(() => {
      const schema = useSidebarStore.getState().schemas.music
      expect(schema.sections).toHaveLength(1)
    })
  })

  it('records per media type whether the server answered', async () => {
    mockedGet.mockImplementation(async (url) => {
      if (url.endsWith('/movies')) throw new Error('Network error')
      return { data: { data: ALL_SCHEMAS.music } }
    })

    const music = renderHook(() => useSidebarConfig('music'))
    const movies = renderHook(() => useSidebarConfig('movies'))
    expect(music.result.current.read).toBeUndefined()

    await waitFor(() => expect(music.result.current.read).toBe('succeeded'))
    await waitFor(() => expect(movies.result.current.read).toBe('failed'))
    expect(useSidebarStore.getState().reads).toEqual({ music: 'succeeded', movies: 'failed' })
  })

  it('takes an answer without sections for a failure, and one with none of its own for the defaults', async () => {
    mockedGet.mockImplementation(async (url) => (
      { data: url.endsWith('/movies') ? null : { data: { mediaType: 'music', sections: [] } } }
    ))

    const music = renderHook(() => useSidebarConfig('music'))
    const movies = renderHook(() => useSidebarConfig('movies'))

    await waitFor(() => expect(music.result.current.read).toBe('succeeded'))
    await waitFor(() => expect(movies.result.current.read).toBe('failed'))
    expect(useSidebarStore.getState().schemas.music).toBe(ALL_SCHEMAS.music)
  })

  it('keeps an empty section', async () => {
    const sections = [{ id: 'music-yours', label: 'Yours', type: 'navigation', items: [] }]
    mockedGet.mockResolvedValueOnce({ data: { data: { mediaType: 'music', sections } } })

    renderHook(() => useSidebarConfig('music'))

    await waitFor(() => expect(useSidebarStore.getState().schemas.music.sections).toEqual(sections))
  })

  it('shares one read per media type until its last user leaves', async () => {
    mockedGet.mockResolvedValue({ data: { data: ALL_SCHEMAS.music } })

    const first = renderHook(() => useSidebarConfig('music'))
    const second = renderHook(() => useSidebarConfig('music'))
    expect(mockedGet).toHaveBeenCalledTimes(1)
    const signal = mockedGet.mock.calls[0][1]?.signal
    first.unmount()
    expect(signal?.aborted).toBe(false)
    await waitFor(() => expect(second.result.current.read).toBe('succeeded'))
    second.unmount()
    expect(signal?.aborted).toBe(true)

    renderHook(() => useSidebarConfig('music'))
    expect(mockedGet).toHaveBeenCalledTimes(2)
  })

  it('reads again at once when asked to', async () => {
    mockedGet.mockRejectedValueOnce(new Error('Network error'))
    const { result } = renderHook(() => useSidebarConfig('music'))
    await waitFor(() => expect(result.current.read).toBe('failed'))

    mockedGet.mockResolvedValueOnce({ data: { data: ALL_SCHEMAS.music } })
    act(() => result.current.retry())

    expect(result.current.read).toBeUndefined()
    await waitFor(() => expect(result.current.read).toBe('succeeded'))
  })

  describe('loading', () => {
    it('lasts until the first answer of a media type, and does not return with its next reader', async () => {
      mockedGet.mockResolvedValue({ data: { data: ALL_SCHEMAS.music } })
      const first = renderHook(() => useSidebarConfig('music'))
      expect(first.result.current.isLoading).toBe(true)
      await waitFor(() => expect(first.result.current.isLoading).toBe(false))
      first.unmount()

      mockedGet.mockReturnValue(new Promise(() => {}))
      expect(renderHook(() => useSidebarConfig('music')).result.current.isLoading).toBe(false)
      expect(renderHook(() => useSidebarConfig('movies')).result.current.isLoading).toBe(true)
    })

    it('ends when the read fails', async () => {
      mockedGet.mockRejectedValueOnce(new Error('Network error'))
      const { result } = renderHook(() => useSidebarConfig('music'))
      await waitFor(() => expect(result.current.isLoading).toBe(false))
      expect(result.current.read).toBe('failed')
    })

    it('ends when the server cannot be reached, because no read starts then', () => {
      mockedGet.mockReturnValue(new Promise(() => {}))
      const { result } = renderHook(() => useSidebarConfig('music'))
      expect(result.current.isLoading).toBe(true)
      act(() => useLiveOutageStore.getState().begin(Date.now()))
      expect(result.current.isLoading).toBe(false)
      act(() => useLiveOutageStore.getState().end())
    })
  })
})
