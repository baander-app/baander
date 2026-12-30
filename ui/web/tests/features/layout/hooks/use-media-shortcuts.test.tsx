import { describe, it, expect, beforeEach, vi } from 'vitest'
import { renderHook, act } from '@testing-library/react'
import { useLibraries } from '@/features/library/hooks/use-libraries'
import { useMediaShortcuts } from '@/features/layout/hooks/use-media-shortcuts'
import { useMediaModeStore } from '@/features/layout/stores/media-mode-store'

vi.mock('@/features/library/hooks/use-libraries', () => ({ useLibraries: vi.fn() }))

function openLibraries(...types: string[]) {
  vi.mocked(useLibraries).mockReturnValue({
    data: types.map((type) => ({ type })),
  } as ReturnType<typeof useLibraries>)
}

// Mock react-router-dom hooks since useMediaShortcuts uses useNavigate/useLocation
const mockNavigate = vi.fn()
vi.mock('react-router-dom', async () => {
  const actual = await vi.importActual('react-router-dom')
  return {
    ...actual,
    useNavigate: () => mockNavigate,
    useLocation: () => ({ pathname: '/music' }),
  }
})

beforeEach(() => {
  localStorage.clear()
  useMediaModeStore.setState({ activeMedia: 'music' })
  mockNavigate.mockClear()
  openLibraries('music')
})

describe('useMediaShortcuts', () => {
  it('Cmd+1 switches to music', () => {
    useMediaModeStore.getState().setActiveMedia('movies')
    renderHook(() => useMediaShortcuts())

    act(() => {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: '1', metaKey: true }))
    })

    expect(useMediaModeStore.getState().activeMedia).toBe('music')
  })

  it('Cmd+2 switches to movies', () => {
    renderHook(() => useMediaShortcuts())

    act(() => {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: '2', metaKey: true }))
    })

    expect(useMediaModeStore.getState().activeMedia).toBe('movies')
  })

  it('Cmd+3 switches to tv', () => {
    renderHook(() => useMediaShortcuts())

    act(() => {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: '3', metaKey: true }))
    })

    expect(useMediaModeStore.getState().activeMedia).toBe('tv')
  })

  it('Cmd+4 switches to podcasts for a member with a library of them', () => {
    openLibraries('music', 'podcast')
    renderHook(() => useMediaShortcuts())

    act(() => {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: '4', metaKey: true }))
    })

    expect(useMediaModeStore.getState().activeMedia).toBe('podcasts')
  })

  it('Cmd+5 switches to concerts', () => {
    renderHook(() => useMediaShortcuts())

    act(() => {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: '5', metaKey: true }))
    })

    expect(useMediaModeStore.getState().activeMedia).toBe('concerts')
  })

  it('Cmd+6 switches to Reading for a member with a library of publications', () => {
    openLibraries('music', 'publication')
    renderHook(() => useMediaShortcuts())

    act(() => {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: '6', metaKey: true }))
    })

    expect(useMediaModeStore.getState().activeMedia).toBe('ebooks')
    expect(mockNavigate).toHaveBeenCalledWith('/reading')
  })

  it('Cmd+7 switches to Audiobooks for a member with a library of them', () => {
    openLibraries('music', 'audiobook')
    renderHook(() => useMediaShortcuts())

    act(() => {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: '7', metaKey: true }))
    })

    expect(useMediaModeStore.getState().activeMedia).toBe('audiobooks')
    expect(mockNavigate).toHaveBeenCalledWith('/audiobooks')
  })

  it.each(['4', '6', '7'])('Cmd+%s does nothing for a member without its library', (key) => {
    renderHook(() => useMediaShortcuts())
    const press = new KeyboardEvent('keydown', { key, metaKey: true, cancelable: true })

    act(() => {
      document.dispatchEvent(press)
    })

    expect(useMediaModeStore.getState().activeMedia).toBe('music')
    expect(mockNavigate).not.toHaveBeenCalled()
    expect(press.defaultPrevented).toBe(false)
  })

  it('does not switch when input is focused', () => {
    renderHook(() => useMediaShortcuts())

    const input = document.createElement('input')
    document.body.appendChild(input)
    input.focus()

    act(() => {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: '2', metaKey: true }))
    })

    expect(useMediaModeStore.getState().activeMedia).toBe('music')
    document.body.removeChild(input)
  })

  it('does not switch on number keys without meta', () => {
    renderHook(() => useMediaShortcuts())

    act(() => {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: '2' }))
    })

    expect(useMediaModeStore.getState().activeMedia).toBe('music')
  })

  it('navigates to media home when not already on it', () => {
    renderHook(() => useMediaShortcuts())

    act(() => {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: '2', metaKey: true }))
    })

    expect(mockNavigate).toHaveBeenCalledWith('/movies')
  })

  it('does not navigate when already on the media route', () => {
    renderHook(() => useMediaShortcuts())

    act(() => {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: '1', metaKey: true }))
    })

    // Already on /music (mocked location), so no navigation
    expect(mockNavigate).not.toHaveBeenCalled()
  })
})
