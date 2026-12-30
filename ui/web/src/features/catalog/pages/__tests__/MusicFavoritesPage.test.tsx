import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import MockAdapter from 'axios-mock-adapter'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { render } from '../../../../../tests/test-utils'
import { MusicFavoritesPage } from '../MusicFavoritesPage'

vi.mock('@/features/auth/stores/auth-store', () => ({
  useAuthStore: { getState: () => ({ accessToken: null, refreshToken: null }) },
}))
vi.mock('@/shared/crypto/dpop-store', () => ({
  getDpopKeyPair: () => null,
  getDpopNonce: () => null,
  setDpopNonce: vi.fn(),
}))
vi.mock('@/shared/crypto/dpop-proof', () => ({ createDpopProof: vi.fn() }))
vi.mock('../../components/ListRow', () => ({
  ListRow: ({ song }: { song: { title: string; index: number } }) => <div>{song.index}. {song.title}</div>,
}))
vi.mock('../../components/AlbumGridItem', () => ({
  AlbumGridItem: ({ title, artistName }: { title: string; artistName?: string }) => <div>{title} by {artistName}</div>,
}))
vi.mock('../../components/ArtistGridItem', () => ({
  ArtistGridItem: ({ name }: { name: string }) => <div>{name}</div>,
}))

const LIMIT = 48

let api: MockAdapter

function meta(page: number, lastPage: number, total: number) {
  return { current_page: page, last_page: lastPage, per_page: LIMIT, total, from: null, to: null }
}

function serve(path: string, page: number, data: unknown[], lastPage = 1, total = data.length) {
  api.onGet(`${path}?page=${page}&limit=${LIMIT}`).reply(200, { data, meta: meta(page, lastPage, total) })
}

function Location() {
  const location = useLocation()
  return <output aria-label="Location">{location.pathname}{location.search}</output>
}

function show(path = '/music/favorites') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/music/favorites" element={<><MusicFavoritesPage /><Location /></>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

function requested() {
  return api.history.get.map(request => request.url)
}

beforeEach(() => {
  api = new MockAdapter(AXIOS_INSTANCE, { onNoMatch: 'throwException' })
})

afterEach(() => {
  api.restore()
})

describe('MusicFavoritesPage', () => {
  it('lists the favorite songs on the first tab, numbered across pages', async () => {
    serve('/api/user/songs/loved', 1, [
      { publicId: 'songHarbour0000000001', title: 'Harbour Lights', available: true, createdAt: '2026-12-01T10:00:00Z', albumId: 'albumLowTide000000001' },
      { publicId: 'songHarbour0000000002', title: 'Ebb', available: true, createdAt: '2026-12-01T10:00:00Z', albumId: 'albumLowTide000000001' },
    ])

    show()

    expect(await screen.findByText('1. Harbour Lights')).toBeInTheDocument()
    expect(screen.getByText('2. Ebb')).toBeInTheDocument()
    expect(screen.getByRole('heading', { level: 1, name: 'Favorites' })).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: 'Songs', selected: true })).toBeInTheDocument()
    expect(screen.queryByRole('navigation', { name: 'Favorite songs pages' })).not.toBeInTheDocument()
    expect(requested()).toEqual([`/api/user/songs/loved?page=1&limit=${LIMIT}`])
  })

  it.each([
    ['songs', '/api/user/songs/loved', 'Favorite a song from its menu to find it here.'],
    ['albums', '/api/user/albums/loved', 'Favorite an album from its menu or page to find it here.'],
    ['artists', '/api/user/artists/loved', 'Favorite an artist from its menu or page to find it here.'],
  ])('says how to add favorite %s when there are none', async (tab, path, emptyText) => {
    serve(path, 1, [])

    show(`/music/favorites?tab=${tab}`)

    expect(await screen.findByText(emptyText)).toBeInTheDocument()
    expect(requested()).toEqual([`${path}?page=1&limit=${LIMIT}`])
  })

  it('opens the page the address names and starts another tab on its first page', async () => {
    serve('/api/user/albums/loved', 2, [
      { publicId: 'albumLowTide000000049', title: 'Low Tide', coverImage: null, artists: [{ name: 'Havnedrengene', role: null }] },
    ], 3, 97)
    serve('/api/user/songs/loved', 1, [
      { publicId: 'songHarbour0000000001', title: 'Harbour Lights', available: true, createdAt: '2026-12-01T10:00:00Z', albumId: 'albumLowTide000000001' },
    ])
    const user = userEvent.setup()
    show('/music/favorites?tab=albums&page=2')

    expect(await screen.findByText('Low Tide by Havnedrengene')).toBeInTheDocument()
    const pages = screen.getByRole('navigation', { name: 'Favorite albums pages' })
    expect(pages).toHaveTextContent('2 / 3')

    await user.click(screen.getByRole('tab', { name: 'Songs' }))

    expect(await screen.findByText('1. Harbour Lights')).toBeInTheDocument()
    expect(screen.getByRole('status', { name: 'Location' })).toHaveTextContent('/music/favorites?tab=songs')
    expect(requested()).toEqual([
      `/api/user/albums/loved?page=2&limit=${LIMIT}`,
      `/api/user/songs/loved?page=1&limit=${LIMIT}`,
    ])
  })

  it('moves between pages of favorite artists', async () => {
    serve('/api/user/artists/loved', 1, [{ publicId: 'artistHavnedreng00001', name: 'Havnedrengene' }], 2, 49)
    serve('/api/user/artists/loved', 2, [{ publicId: 'artistStrandeng000049', name: 'Strandeng' }], 2, 49)
    const user = userEvent.setup()
    show('/music/favorites?tab=artists')
    expect(await screen.findByText('Havnedrengene')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Previous' })).toBeDisabled()

    await user.click(screen.getByRole('button', { name: 'Next' }))

    expect(await screen.findByText('Strandeng')).toBeInTheDocument()
    expect(screen.getByRole('status', { name: 'Location' })).toHaveTextContent('/music/favorites?tab=artists&page=2')
    expect(screen.getByRole('button', { name: 'Next' })).toBeDisabled()
  })

  it('moves to the last page when the page the address names is past it', async () => {
    serve('/api/user/albums/loved', 3, [], 2, 96)
    serve('/api/user/albums/loved', 2, [
      { publicId: 'albumLowTide000000049', title: 'Low Tide', coverImage: null, artists: [{ name: 'Havnedrengene', role: null }] },
    ], 2, 96)
    show('/music/favorites?tab=albums&page=3')

    expect(await screen.findByText('Low Tide by Havnedrengene')).toBeInTheDocument()
    expect(screen.getByRole('status', { name: 'Location' })).toHaveTextContent('/music/favorites?tab=albums&page=2')
    expect(screen.getByRole('navigation', { name: 'Favorite albums pages' })).toHaveTextContent('2 / 2')
  })

  it('asks for the whole page when the address names a fractional one', async () => {
    serve('/api/user/albums/loved', 2, [
      { publicId: 'albumLowTide000000049', title: 'Low Tide', coverImage: null, artists: [{ name: 'Havnedrengene', role: null }] },
    ], 3, 97)
    show('/music/favorites?tab=albums&page=2.5')

    expect(await screen.findByText('Low Tide by Havnedrengene')).toBeInTheDocument()
    expect(requested()).toEqual([`/api/user/albums/loved?page=2&limit=${LIMIT}`])
  })

  it('says a tab could not load and loads it again on Retry', async () => {
    api.onGet(`/api/user/songs/loved?page=1&limit=${LIMIT}`).replyOnce(500)
    serve('/api/user/songs/loved', 1, [])
    const user = userEvent.setup()
    show()

    expect(await screen.findByRole('alert')).toHaveTextContent('Could not load your favorite songs.')

    await user.click(screen.getByRole('button', { name: 'Retry' }))

    await waitFor(() => expect(screen.getByText('Favorite a song from its menu to find it here.')).toBeInTheDocument())
  })
})
