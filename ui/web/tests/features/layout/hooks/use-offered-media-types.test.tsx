import { beforeEach, describe, expect, it, vi } from 'vitest'
import { act, renderHook } from '@testing-library/react'
import { MemoryRouter, useLocation } from 'react-router-dom'
import { useMediaTypeExit, useOfferedMediaTypes, useRememberedMediaTypes } from '@/features/layout/hooks/use-offered-media-types'
import { useMediaModeStore } from '@/features/layout/stores/media-mode-store'
import { useLibraries } from '@/features/library/hooks/use-libraries'

vi.mock('@/features/library/hooks/use-libraries', () => ({ useLibraries: vi.fn() }))

const FOR_EVERYBODY = ['music', 'movies', 'tv', 'concerts']

function openLibraries(...types: string[]) {
  answer(types.map((type) => ({ type })))
}

function answer(data: { type: string }[] | undefined) {
  vi.mocked(useLibraries).mockReturnValue({ data } as ReturnType<typeof useLibraries>)
}

beforeEach(() => {
  localStorage.clear()
  useMediaModeStore.setState({ activeMedia: 'music', lastOffered: [] })
})

describe('the media types that are offered', () => {
  it('are all seven for a member with a library of each', () => {
    openLibraries('publication', 'audiobook', 'podcast')
    expect(renderHook(() => useOfferedMediaTypes()).result.current)
      .toEqual(['music', 'movies', 'tv', 'podcasts', 'audiobooks', 'concerts', 'ebooks'])
  })

  it.each([
    ['podcast', 'podcasts'],
    ['audiobook', 'audiobooks'],
    ['publication', 'ebooks'],
  ])('need a library of the type %s for %s, and keep the others without one', (library, media) => {
    openLibraries('music', library)
    const offered = renderHook(() => useOfferedMediaTypes()).result.current
    expect(offered.filter((type) => !FOR_EVERYBODY.includes(type))).toEqual([media])

    openLibraries()
    expect(renderHook(() => useOfferedMediaTypes()).result.current).toEqual(FOR_EVERYBODY)
  })

  it('keep the one that a member left the app in until the libraries are known', () => {
    answer(undefined)
    expect(renderHook(() => useOfferedMediaTypes()).result.current).toEqual(FOR_EVERYBODY)

    act(() => useMediaModeStore.setState({ activeMedia: 'audiobooks' }))
    expect(renderHook(() => useOfferedMediaTypes()).result.current).toEqual(['music', 'movies', 'tv', 'audiobooks', 'concerts'])
  })

  it('are those of the last time until the libraries are known, so that no button moves', () => {
    openLibraries('audiobook')
    renderHook(() => useRememberedMediaTypes())
    answer(undefined)
    renderHook(() => useRememberedMediaTypes())
    expect(renderHook(() => useOfferedMediaTypes()).result.current).toEqual(['music', 'movies', 'tv', 'audiobooks', 'concerts'])

    openLibraries('music')
    expect(renderHook(() => useOfferedMediaTypes()).result.current).toEqual(FOR_EVERYBODY)
  })

  it('are the same list until another one is offered', () => {
    openLibraries('audiobook')
    const { result, rerender } = renderHook(() => useOfferedMediaTypes())
    const [before] = [result.current]
    openLibraries('audiobook', 'music')
    rerender()
    expect(result.current).toBe(before)
  })
})

describe('a member whose last library of the open media type is gone', () => {
  function renderExit(address: string) {
    return renderHook(() => {
      useMediaTypeExit()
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

  it('stays where the library is another one', () => {
    useMediaModeStore.setState({ activeMedia: 'audiobooks' })
    openLibraries('audiobook')
    const { result } = renderExit('/audiobooks/books/salt-road')

    expect(useMediaModeStore.getState().activeMedia).toBe('audiobooks')
    expect(result.current).toBe('/audiobooks/books/salt-road')
  })

  it('stays on a page that belongs to no media type', () => {
    openLibraries('music')
    const { result } = renderExit('/settings')

    expect(useMediaModeStore.getState().activeMedia).toBe('music')
    expect(result.current).toBe('/settings')
  })

  it('stays there while the libraries are not known', () => {
    answer(undefined)
    const { result } = renderExit('/reading')

    expect(useMediaModeStore.getState().activeMedia).toBe('ebooks')
    expect(result.current).toBe('/reading')
  })
})
