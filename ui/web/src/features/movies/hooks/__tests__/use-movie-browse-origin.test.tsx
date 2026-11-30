import { useRef } from 'react'
import { MemoryRouter, Route, Routes, useNavigate } from 'react-router-dom'
import { cleanup, fireEvent, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { useMovieBrowseOrigin } from '../use-movie-browse-origin'

function Browse() {
  const content = useRef<HTMLDivElement>(null)
  const navigate = useNavigate()
  useMovieBrowseOrigin(content, true)

  return (
    <>
      <div ref={content} data-testid="movie-scroll">
        <button data-movie-id="movie" onClick={() => useSelectionStore.getState().select('movie', 'movie')}>
          Preview movie
        </button>
      </div>
      <button onClick={() => navigate('/movies/movie')}>Open from preview</button>
    </>
  )
}

function Detail() {
  const navigate = useNavigate()
  return <button onClick={() => navigate(-1)}>Back</button>
}

beforeEach(() => {
  useSelectionStore.getState().clear()
  Object.defineProperty(HTMLElement.prototype, 'scrollTo', {
    configurable: true,
    value: vi.fn(function (this: HTMLElement, options: ScrollToOptions) {
      this.scrollTop = options.top ?? 0
    }),
  })
})
afterEach(() => {
  cleanup()
  Reflect.deleteProperty(HTMLElement.prototype, 'scrollTo')
  vi.restoreAllMocks()
})

describe('movie browsing origin', () => {
  it('restores scroll, selection and focus after detail opened from the preview panel', async () => {
    render(
      <MemoryRouter initialEntries={['/movies/browse?page=2']}>
        <Routes>
          <Route path="/movies/browse" element={<Browse />} />
          <Route path="/movies/movie" element={<Detail />} />
        </Routes>
      </MemoryRouter>,
    )

    const container = screen.getByTestId('movie-scroll')
    container.scrollTop = 340
    fireEvent.click(screen.getByRole('button', { name: 'Preview movie' }))
    fireEvent.scroll(container)
    fireEvent.click(screen.getByRole('button', { name: 'Open from preview' }))
    fireEvent.click(screen.getByRole('button', { name: 'Back' }))

    await waitFor(() => expect(screen.getByTestId('movie-scroll').scrollTop).toBe(340))
    expect(screen.getByRole('button', { name: 'Preview movie' })).toHaveFocus()
    expect(useSelectionStore.getState().selectedId).toBe('movie')
  })
})
