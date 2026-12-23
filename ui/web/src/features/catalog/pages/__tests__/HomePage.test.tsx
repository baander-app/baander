import { describe, it, expect, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { ThemeProvider as SCTypedThemeProvider } from 'styled-components'
import { resolveTheme } from '@/shared/theme/resolve-theme'

const testTheme = resolveTheme('dark', 'violet')

vi.mock('@/shared/api-client/gen/endpoints', () => ({
  useGetAlbumIndex: (params: { sort?: string; order?: string }) => ({
    data: {
      data: [{
        publicId: params.sort === 'added' && params.order === 'desc' ? 'newest-album' : 'album-1',
        title: params.sort === 'added' && params.order === 'desc' ? 'Newest Live' : 'Rammstein Live',
        language: 'de',
        artists: [{ name: 'Rammstein', role: null }],
        coverImage: null,
      }],
    },
    isPending: false,
  }),
  useGetActivityHistory: () => ({
    data: {
      data: [{
        songTitle: '花',
        songAvailable: false,
        songPublicId: 'song-1',
        albumPublicId: 'album-2',
        albumTitle: 'Album',
        artistName: 'Artist',
      }],
    },
    isPending: false,
  }),
}))

const { playlistIndex } = vi.hoisted(() => ({
  playlistIndex: { rows: [] as { publicId: string; name: string; isSmart: boolean; songCount: number }[] },
}))

vi.mock('@/features/playlist/hooks/use-playlist-index', () => ({
  usePlaylistIndex: () => ({ data: { data: playlistIndex.rows }, isPending: false }),
}))

vi.mock('@/features/catalog/hooks/use-for-you-view-model', () => ({
  useForYouViewModel: () => ({ songs: [], isLoading: false }),
}))

vi.mock('@/features/catalog/hooks/use-starred-stations', () => ({
  useStarredStations: () => ({ data: [], isPending: false }),
}))

vi.mock('@/features/catalog/hooks/use-play-album', () => ({
  usePlayAlbum: () => ({ playAlbum: vi.fn() }),
}))

vi.mock('@/features/player/stores/player-store', () => ({
  usePlayerStore: (selector: (s: Record<string, unknown>) => unknown) => selector({ playTrack: vi.fn() }),
}))

vi.mock('@/features/layout/stores/context-panel-store', () => ({
  useContextPanelStore: (selector: (s: Record<string, unknown>) => unknown) => selector({ setSelectedItem: vi.fn() }),
}))

vi.mock('@/features/radio/hooks/use-radio-playback', () => ({
  useRadioPlayback: () => ({ start: vi.fn() }),
}))

vi.mock('@/features/radio/stores/radio-store', () => ({
  useRadioStore: (selector: (s: Record<string, unknown>) => unknown) => selector({ activeStation: null, isPlaying: false }),
}))

vi.mock('@/shared/hooks/use-image-blob', () => ({
  useImageBlob: () => ({ src: null, isLoading: false }),
}))

import { HomePage } from '../HomePage'

function renderPage() {
  render(<SCTypedThemeProvider theme={testTheme}><HomePage /></SCTypedThemeProvider>)
}

describe('HomePage', () => {
  it('shows the albums added last under Recently Added, and the others under Albums', () => {
    renderPage()
    const titles = screen.getAllByText(/ Live$/).map((title) => title.textContent)
    expect(titles).toEqual(['Newest Live', 'Rammstein Live'])
  })

  it('sets an album card title in the album language and its artist in the interface language', () => {
    renderPage()
    for (const title of screen.getAllByText('Rammstein Live')) {
      expect(title).toHaveAttribute('lang', 'de')
    }
    for (const artist of screen.getAllByText('Rammstein')) {
      expect(artist).toHaveAttribute('lang', 'en')
    }
  })

  it('shows every playlist the paging hook read, past the first page', () => {
    playlistIndex.rows = Array.from({ length: 101 }, (_, index) => ({
      publicId: `playlist-${index}`,
      name: `Playlist ${String(index + 1).padStart(3, '0')}`,
      isSmart: false,
      songCount: 0,
    }))
    renderPage()

    expect(screen.getByText('Playlist 101')).toBeInTheDocument()
    playlistIndex.rows = []
  })

  it('keeps a recently played song title apart from its unavailable note', () => {
    renderPage()
    const title = screen.getByText('花')
    expect(title).toHaveAttribute('lang')
    expect(title).not.toHaveTextContent('Unavailable')
    expect(screen.getByText('· Unavailable')).not.toHaveAttribute('lang')
  })
})
