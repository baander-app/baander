import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { ThemeProvider } from 'styled-components'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { resolveTheme } from '@/shared/theme/resolve-theme'
import { SongPreviewPanel } from '../SongPreviewPanel'

vi.mock('@/shared/api-client/gen/endpoints', async original => ({
  ...await original<typeof import('@/shared/api-client/gen/endpoints')>(),
  useGetSongShow: () => ({ isLoading: false, error: null, data: { data: {
    publicId: 'song', title: 'So What', track: 1, length: 562, bitrate: 1_411_200, available: true,
  } } }),
  useGetAlbumShow: () => ({ isLoading: false, error: null, data: undefined }),
}))

afterEach(cleanup)

describe('song details', () => {
  it('shows the bitrate in kilobits per second', () => {
    render(
      <QueryClientProvider client={new QueryClient()}>
        <MemoryRouter>
          <ThemeProvider theme={resolveTheme('dark', 'violet')}><SongPreviewPanel publicId="song" /></ThemeProvider>
        </MemoryRouter>
      </QueryClientProvider>
    )
    expect(screen.getByText('1411 kbps')).toBeInTheDocument()
  })
})
