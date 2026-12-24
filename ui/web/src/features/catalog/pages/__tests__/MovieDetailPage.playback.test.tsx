import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { render } from '../../../../../tests/test-utils'
import { requestVideoPlayback } from '../../services/video-playback'
import { useVideoPresentation } from '../../stores/video-presentation-store'
import { MovieDetailPage } from '../MovieDetailPage'

const BACKDROP = '/api/movies/movie/backdrop'

// The party entries have their own tests; here the movie's menu goes without them.
vi.mock('@/features/party/hooks/use-party-item-actions', () => ({ usePartyItemActions: () => () => [] }))
vi.mock('@/shared/api-client/gen/endpoints', () => ({
  useGetMovieShow: () => ({
    data: {
      data: {
        publicId: 'movie',
        title: 'Fixture movie',
        backdropUrl: BACKDROP,
        defaultVideoPublicId: 'feature-video',
        metadataSource: 'tmdb',
        videos: [
          {
            publicId: 'feature-video',
            width: 1920,
            height: 1080,
            duration: 180,
            positionSeconds: null,
            source: { kind: 'file', format: null, name: null, menu: false, playable: true, unavailableReason: null },
          },
        ],
        extras: [
          {
            placementPublicId: 'extra-placement',
            videoPublicId: 'extra-video',
            kind: 'behind_the_scenes',
            duration: 60,
            positionSeconds: null,
          },
        ],
      },
    },
    isLoading: false,
    isError: false,
    refetch: vi.fn(),
  }),
  usePutActivityWatchedUpdate: () => ({ isPending: false }),
}))
// Nothing plays yet, so each Play loads its title.
vi.mock('@/features/session/hooks/use-playback-session', () => ({
  usePlaybackSession: () => ({
    snapshot: {
      media: null,
      position: 0,
      activeIncarnationId: null,
      transfer: null,
      destinations: [],
      observedState: 'stopped',
    },
    endpoint: { incarnationId: 'local' },
    connected: true,
  }),
}))
vi.mock('@/features/catalog/services/video-playback', () => ({
  requestVideoPlayback: vi.fn(() => new Promise<void>(() => {})),
}))
vi.mock('@/shared/hooks/use-image-blob', () => ({
  useImageBlob: () => ({ src: null, isLoading: false }),
}))
vi.mock('@/features/catalog/hooks/use-disc-menu-session', () => ({
  useDiscMenuSession: () => ({
    view: { session: null, failure: null },
    controls: { returnToMenu: vi.fn(), titleEnded: vi.fn(), togglePopup: vi.fn(), key: vi.fn(), close: vi.fn() },
  }),
}))
vi.mock('@/features/catalog/components/MoviePlayerOverlay', () => ({
  MoviePlayerOverlay: ({ title, artwork, onLeave }: { title: string; artwork?: string | null; onLeave?: () => void }) => (
    <div role="dialog" aria-label={title} data-artwork={artwork ?? ''}>
      <button type="button" onClick={onLeave}>Leave</button>
    </div>
  ),
}))
vi.mock('@/features/catalog/components/DiscMenuOverlay', () => ({ DiscMenuOverlay: () => null }))
vi.mock('@/features/catalog/components/WorkPeople', () => ({ WorkPeople: () => null }))
vi.mock('@/features/catalog/components/MovieMetadata', () => ({ MovieMetadata: () => null }))

afterEach(() => {
  cleanup()
})

beforeEach(() => {
  vi.mocked(requestVideoPlayback).mockClear()
  useVideoPresentation.getState().select('')
})

function renderMovie() {
  render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter initialEntries={['/movies/movie']}>
        <Routes>
          <Route path="/movies/:publicId" element={<MovieDetailPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>
  )
}

describe('movie detail playback', () => {
  it('opens the player at Play with the movie backdrop while the title loads', () => {
    renderMovie()

    fireEvent.click(screen.getByRole('button', { name: 'Play' }))

    expect(screen.getByRole('dialog', { name: 'Fixture movie' })).toHaveAttribute('data-artwork', BACKDROP)
    expect(useVideoPresentation.getState().waiting).toMatchObject({ cause: 'start', target: null })
  })

  it('gives an extra the backdrop of its movie', () => {
    renderMovie()

    fireEvent.click(screen.getByRole('button', { name: 'Play Behind the scenes' }))

    expect(screen.getByRole('dialog', { name: 'Behind the scenes' })).toHaveAttribute('data-artwork', BACKDROP)
  })

  it('gives up the Play that is still loading as the viewer leaves the player', () => {
    renderMovie()
    fireEvent.click(screen.getByRole('button', { name: 'Play' }))
    const [, options] = vi.mocked(requestVideoPlayback).mock.calls[0]

    fireEvent.click(screen.getByRole('button', { name: 'Leave' }))

    expect(options?.abandon?.aborted).toBe(true)
  })
})
