import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { useSelectionStore } from '../../stores/selection-store'
import { MovieGridItem } from '../MovieGridItem'

it('selects a movie on click and opens details on Enter', async () => {
  const captureOrigin = vi.fn()
  const movie = { publicId: 'night-signal', title: 'Night Signal' }
  render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter initialEntries={['/movies/browse']}>
        <Routes>
          <Route path="/movies/browse" element={<MovieGridItem movie={movie} onOpen={captureOrigin} />} />
          <Route path="/movies/:publicId" element={<h1>Movie detail</h1>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )

  const user = userEvent.setup()
  const poster = screen.getByRole('button', { name: 'Preview Night Signal' })
  await user.click(poster)
  expect(useSelectionStore.getState().selectedId).toBe(movie.publicId)
  expect(useSelectionStore.getState().selectedType).toBe('movie')
  expect(screen.queryByRole('heading', { name: 'Movie detail' })).toBeNull()

  await user.keyboard('{Enter}')
  expect(captureOrigin).toHaveBeenCalledWith(movie.publicId)
  expect(screen.getByRole('heading', { name: 'Movie detail' })).toBeInTheDocument()
})
