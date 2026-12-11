import { useContext } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, screen } from '@testing-library/react'
import type { MovieResource } from '@/shared/api-client/gen/endpoints'
import { render } from '../../../../../tests/test-utils'
import { MovieActionContext, type MovieCardData } from '../../movie-action-context'
import { MovieActionProvider } from '../MovieActionProvider'

const BACKDROP = '/api/movies/movie/backdrop'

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
vi.mock('@/features/catalog/components/MoviePlayerOverlay', () => ({
  MoviePlayerOverlay: ({ title, artwork }: { title: string; artwork?: string | null }) => (
    <div role="dialog" aria-label={title} data-artwork={artwork ?? ''} />
  ),
}))

/** A row of the movie list, as the grid hands it to the movie actions. */
const row: MovieCardData & Pick<MovieResource, 'backdropUrl'> = {
  publicId: 'movie',
  title: 'Fixture movie',
  backdropUrl: BACKDROP,
  defaultVideoPublicId: 'feature-video',
  videos: [{ publicId: 'feature-video', duration: 180, positionSeconds: null }],
}

function PlayButton() {
  const actions = useContext(MovieActionContext)

  return (
    <button type="button" onClick={() => actions?.play(row)}>
      Play row
    </button>
  )
}

afterEach(() => {
  cleanup()
})

describe('movie actions', () => {
  it('opens the player of a movie list row on its backdrop', async () => {
    render(
      <QueryClientProvider client={new QueryClient()}>
        <MovieActionProvider>
          <PlayButton />
        </MovieActionProvider>
      </QueryClientProvider>
    )

    fireEvent.click(screen.getByRole('button', { name: 'Play row' }))

    expect(await screen.findByRole('dialog', { name: 'Fixture movie' })).toHaveAttribute('data-artwork', BACKDROP)
  })
})
