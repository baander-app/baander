import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import type { TvEpisodeResource } from '@/shared/api-client/gen/endpoints'
import { render } from '../../../../../tests/test-utils'
import { TVEpisodeDetailPage, TVSeriesDetailPage } from '../TVDetailPage'

const STILL = '/api/tv/episodes/pilot/still'

const pilot: TvEpisodeResource = {
  publicId: 'pilot',
  name: 'Pilot',
  overview: null,
  stillUrl: STILL,
  airDate: null,
  seasonNumber: 1,
  episodeNumber: 1,
  seriesPublicId: 'series',
  seriesName: 'Fixture series',
  seasonPublicId: 'season',
  absoluteNumber: null,
  libraryPublicId: 'library',
  metadataSource: 'tvdb',
  watched: false,
  progress: null,
  defaultVideoPublicId: 'pilot-video',
  videos: [
    {
      publicId: 'pilot-video',
      duration: 100,
      width: 1920,
      height: 1080,
      videoBitrate: null,
      positionSeconds: null,
      lastPlayedAt: null,
      source: { kind: 'file', format: null, name: null, menu: false, playable: true, unavailableReason: null },
    },
  ],
}
const stillless: TvEpisodeResource = {
  ...pilot,
  publicId: 'second',
  name: 'Second episode',
  episodeNumber: 2,
  stillUrl: null,
  defaultVideoPublicId: 'second-video',
  videos: [{ ...pilot.videos[0], publicId: 'second-video' }],
}

const BACKDROP = 'https://images.baander.app/fixture-series/backdrop.jpg'
const series = vi.hoisted(() => ({ backdropUrl: null as string | null }))

vi.mock('@/shared/api-client/gen/endpoints', async importOriginal => ({
  ...await importOriginal<typeof import('@/shared/api-client/gen/endpoints')>(),
  useTvSeriesShow: () => ({
    data: {
      data: {
        publicId: 'series',
        name: 'Fixture series',
        posterUrl: null,
        backdropUrl: series.backdropUrl,
        overview: null,
        libraryPublicId: 'library',
        metadataSource: 'tvdb',
        extras: [{
          publicId: 'trailer-video',
          placementPublicId: 'trailer-placement',
          videoPublicId: 'trailer-video',
          kind: 'trailer',
          width: 1920,
          height: 1080,
          duration: 120,
          videoBitrate: null,
          positionSeconds: null,
          lastPlayedAt: null,
          disc: null,
        }],
        seasons: [{ publicId: 'season', number: 1, name: null, ownedCount: 2, totalCount: 2, watchedCount: 0 }],
        unseasonedCount: 0,
      },
    },
  }),
  useGetContinueWatching: () => ({ isPending: false }),
  useGetUpNext: () => ({ isPending: false }),
  useTvSeriesEpisodes: () => ({
    data: { data: [pilot, stillless], meta: { current_page: 1, last_page: 1 } },
  }),
  useTvEpisodeShow: () => ({ data: { data: pilot } }),
}))
// Nothing plays yet, so each Play loads its episode.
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
vi.mock('@/shared/hooks/use-image-blob', () => ({
  useImageBlob: () => ({ src: null, isLoading: false }),
}))
vi.mock('@/features/catalog/components/WorkPeople', () => ({ WorkPeople: () => null }))
vi.mock('@/features/catalog/components/MoviePlayerOverlay', () => ({
  MoviePlayerOverlay: ({ title, artwork }: { title: string; artwork?: string | null }) => (
    <div role="dialog" aria-label={title} data-artwork={artwork ?? ''} />
  ),
}))

afterEach(() => {
  cleanup()
  series.backdropUrl = null
})

function renderAt(path: string) {
  render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/tv/series/:publicId" element={<TVSeriesDetailPage />} />
          <Route path="/tv/episodes/:publicId" element={<TVEpisodeDetailPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>
  )
}

describe('episode playback artwork', () => {
  it('opens the player on the still of an episode played from its series', () => {
    renderAt('/tv/series/series')

    fireEvent.click(screen.getByRole('button', { name: 'Play Pilot' }))

    expect(screen.getByRole('dialog', { name: 'Pilot' })).toHaveAttribute('data-artwork', STILL)
  })

  it('gives an episode without a still no artwork', () => {
    renderAt('/tv/series/series')

    fireEvent.click(screen.getByRole('button', { name: 'Play Second episode' }))

    expect(screen.getByRole('dialog', { name: 'Second episode' })).toHaveAttribute('data-artwork', '')
  })

  it('opens the player on the still of an episode played from its own page', () => {
    renderAt('/tv/episodes/pilot')

    fireEvent.click(screen.getByRole('button', { name: 'Play' }))

    expect(screen.getByRole('dialog', { name: 'Pilot' })).toHaveAttribute('data-artwork', STILL)
  })
})

describe('series extra playback artwork', () => {
  it('opens a series extra on the series backdrop', () => {
    series.backdropUrl = BACKDROP
    renderAt('/tv/series/series')

    fireEvent.click(screen.getByRole('button', { name: 'Play Trailer' }))

    expect(screen.getByRole('dialog', { name: 'Trailer' })).toHaveAttribute('data-artwork', BACKDROP)
  })

  it('opens a series extra on black when the series has no backdrop', () => {
    renderAt('/tv/series/series')

    fireEvent.click(screen.getByRole('button', { name: 'Play Trailer' }))

    expect(screen.getByRole('dialog', { name: 'Trailer' })).toHaveAttribute('data-artwork', '')
  })
})
