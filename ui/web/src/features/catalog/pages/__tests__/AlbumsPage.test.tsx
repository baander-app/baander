import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'

const navigate = vi.hoisted(() => vi.fn())
vi.mock('react-router-dom', async (importOriginal) => ({
  ...await importOriginal<typeof import('react-router-dom')>(),
  useNavigate: () => navigate,
}))
// They have their own tests; here they stay out of the album's menu.
vi.mock('@/features/party/components/PartyMenuItems', () => ({ PartyMenuItems: () => null }))
vi.mock('@/features/catalog/components/menus/FavoriteMenuItem', () => ({ FavoriteMenuItem: () => null }))
vi.mock('@/features/playlist/components/AddToPlaylistDialog', () => ({ AddToPlaylistDialog: () => null }))
vi.mock('@/shared/hooks/use-image-blob', () => ({ useImageBlob: () => ({ src: null, isLoading: false }) }))

vi.mock('@/shared/api-client/gen/endpoints', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/shared/api-client/gen/endpoints')>(),
  useGetGenreIndex: () => ({ data: undefined }),
  useGetAlbumIndex: () => ({
    isPending: false,
    isLoadingError: false,
    data: {
      data: [{
        publicId: 'album-1',
        title: 'Low Tide Radio',
        type: 'album',
        artists: [
          { publicId: 'artist-1', name: 'Kajplads 9', role: 'primary' },
          { publicId: 'artist-2', name: 'Astrid Villaume', role: 'featured' },
        ],
      }],
      meta: { currentPage: 1, lastPage: 1, total: 1 },
    },
  }),
}))

import { AlbumsPage } from '../AlbumsPage'

describe('AlbumsPage', () => {
  beforeEach(() => {
    localStorage.clear()
    navigate.mockClear()
  })

  it.each(['grid', 'list'])('names the artists of an album in the %s and leads to the first one', async (view) => {
    localStorage.setItem('albums-view', view)
    render(<MemoryRouter><AlbumsPage /></MemoryRouter>)

    fireEvent.contextMenu(screen.getByText('Kajplads 9, Astrid Villaume'))
    await userEvent.setup().click(await screen.findByRole('menuitem', { name: /go to artist/i }))

    expect(navigate).toHaveBeenCalledWith(expect.stringContaining('artist-1'))
  })
})
