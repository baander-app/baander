import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AxiosError, type AxiosResponse } from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, cleanup, fireEvent, screen, waitFor } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { render } from '../../../../../tests/test-utils'
import { getGetMovieShowQueryKey } from '@/shared/api-client/gen/endpoints'
import { customInstance } from '@/shared/api-client/axios-instance'
import { MovieDetailPage } from '../MovieDetailPage'

vi.mock('@/shared/api-client/axios-instance', async original => ({
  ...await original<typeof import('@/shared/api-client/axios-instance')>(),
  customInstance: vi.fn(),
}))
vi.mock('@/features/party/hooks/use-party-item-actions', () => ({ usePartyItemActions: () => () => [] }))
vi.mock('@/features/session/hooks/use-playback-session', () => ({
  usePlaybackSession: () => ({
    snapshot: { media: null, position: 0, activeIncarnationId: null, transfer: null, destinations: [], observedState: 'stopped' },
    endpoint: { incarnationId: 'local' },
    connected: true,
  }),
}))
vi.mock('@/features/catalog/services/video-playback', () => ({
  requestVideoPlayback: vi.fn(() => new Promise<void>(() => {})),
}))
vi.mock('@/shared/hooks/use-image-blob', () => ({ useImageBlob: () => ({ src: null, isLoading: false }) }))
vi.mock('@/features/catalog/hooks/use-disc-menu-session', () => ({
  useDiscMenuSession: () => ({
    view: { session: null, failure: null },
    controls: { returnToMenu: vi.fn(), titleEnded: vi.fn(), togglePopup: vi.fn(), key: vi.fn(), close: vi.fn() },
  }),
}))
vi.mock('@/features/catalog/components/MoviePlayerOverlay', () => ({
  MoviePlayerOverlay: ({ title }: { title: string }) => <div role="dialog" aria-label={title} />,
}))
vi.mock('@/features/catalog/components/DiscMenuOverlay', () => ({ DiscMenuOverlay: () => null }))
vi.mock('@/features/catalog/components/WorkPeople', () => ({ WorkPeople: () => null }))
vi.mock('@/features/catalog/components/MovieMetadata', () => ({ MovieMetadata: () => null }))

const movie = {
  data: {
    publicId: 'movie', title: 'Fixture movie', backdropUrl: null, defaultVideoPublicId: 'feature-video', metadataSource: 'tmdb',
    videos: [{
      publicId: 'feature-video', width: 1920, height: 1080, duration: 180, positionSeconds: null,
      source: { kind: 'file', format: null, name: null, menu: false, playable: true, unavailableReason: null },
    }],
    extras: [],
  },
}
const unreachable = new AxiosError('Bad gateway', 'ERR_BAD_RESPONSE', undefined, undefined, { status: 502 } as AxiosResponse)

function renderMovie() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/movies/movie']}>
        <Routes>
          <Route path="/movies/:publicId" element={<MovieDetailPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>
  )
  return client
}

describe('a movie page that refreshes', () => {
  beforeEach(() => {
    vi.mocked(customInstance).mockReset()
  })
  afterEach(cleanup)

  it('keeps the movie and its open player when the server cannot be reached', async () => {
    vi.mocked(customInstance).mockResolvedValue(movie)
    const client = renderMovie()
    fireEvent.click(await screen.findByRole('button', { name: 'Play' }))
    expect(screen.getByRole('dialog', { name: 'Fixture movie' })).toBeInTheDocument()

    vi.mocked(customInstance).mockRejectedValue(unreachable)
    await act(() => client.invalidateQueries())
    await waitFor(() => expect(client.getQueryState(getGetMovieShowQueryKey('movie'))?.status).toBe('error'))

    expect(screen.getByRole('dialog', { name: 'Fixture movie' })).toBeInTheDocument()
    expect(screen.queryByText('Failed to load movie')).not.toBeInTheDocument()
  })

  it('says that the movie could not be loaded when there is nothing to show', async () => {
    vi.mocked(customInstance).mockRejectedValue(unreachable)
    renderMovie()

    expect(await screen.findByRole('alert')).toHaveTextContent('Failed to load movie')
  })
})
