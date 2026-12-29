import { beforeEach, describe, expect, it, vi } from 'vitest'
import { act, renderHook } from '@testing-library/react'
import { MemoryRouter, useLocation } from 'react-router-dom'
import { useOfferedMediaTypes, useReadingExit } from '@/features/layout/hooks/use-offered-media-types'
import { useMediaModeStore } from '@/features/layout/stores/media-mode-store'
import { useLibraries } from '@/features/library/hooks/use-libraries'

vi.mock('@/features/library/hooks/use-libraries', () => ({ useLibraries: vi.fn() }))

const WITHOUT_READING = ['music', 'movies', 'tv', 'podcasts', 'concerts']

function openLibraries(...types: string[]) {
  answer(types.map((type) => ({ type })))
}

function answer(data: { type: string }[] | undefined) {
  vi.mocked(useLibraries).mockReturnValue({ data } as ReturnType<typeof useLibraries>)
}

beforeEach(() => {
  localStorage.clear()
  useMediaModeStore.setState({ activeMedia: 'music' })
})

describe('the media types that are offered', () => {
  it('include Reading for a member with a library of publications', () => {
    openLibraries('music', 'publication')
    expect(renderHook(() => useOfferedMediaTypes()).result.current).toEqual([...WITHOUT_READING, 'ebooks'])
  })

  it('leave Reading out without one, and keep the others', () => {
    openLibraries()
    expect(renderHook(() => useOfferedMediaTypes()).result.current).toEqual(WITHOUT_READING)
  })

  it('keep Reading for a member who left the app there until the libraries are known', () => {
    answer(undefined)
    expect(renderHook(() => useOfferedMediaTypes()).result.current).toEqual(WITHOUT_READING)

    act(() => useMediaModeStore.setState({ activeMedia: 'ebooks' }))
    expect(renderHook(() => useOfferedMediaTypes()).result.current).toContain('ebooks')
  })
})

describe('a member whose last library of publications is gone', () => {
  function renderExit(address: string) {
    return renderHook(() => {
      useReadingExit()
      return useLocation().pathname
    }, {
      wrapper: ({ children }) => <MemoryRouter initialEntries={[address]}>{children}</MemoryRouter>,
    })
  }

  beforeEach(() => useMediaModeStore.setState({ activeMedia: 'ebooks' }))

  it('lands on the first media type', () => {
    openLibraries('music')
    const { result } = renderExit('/reading/publications/harbour')

    expect(useMediaModeStore.getState().activeMedia).toBe('music')
    expect(result.current).toBe('/music')
  })

  it('stays on a page that belongs to no media type', () => {
    openLibraries('music')
    const { result } = renderExit('/settings')

    expect(useMediaModeStore.getState().activeMedia).toBe('music')
    expect(result.current).toBe('/settings')
  })

  it('stays in Reading while the libraries are not known', () => {
    answer(undefined)
    const { result } = renderExit('/reading')

    expect(useMediaModeStore.getState().activeMedia).toBe('ebooks')
    expect(result.current).toBe('/reading')
  })
})
