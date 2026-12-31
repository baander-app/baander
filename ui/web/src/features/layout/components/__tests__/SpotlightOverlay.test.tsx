import { cleanup, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { aBook } from '@/features/audiobooks/__tests__/fixtures'
import { aBook as aPrintedBook } from '@/features/books/__tests__/fixtures'
import { anEpisode, aShow } from '@/features/podcasts/__tests__/fixtures'
import { aComic, anIssueOf, aPublication, dayName, pageOf, renderAt } from '@/features/reading/__tests__/fixtures'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { bookIndex } from '@/shared/api-client/gen/endpoints'
import { SpotlightOverlay } from '../SpotlightOverlay'

const offered = vi.hoisted(() => ({ types: ['music', 'ebooks'], reads: { issues: true, books: false } }))

vi.mock('@/shared/api-client/axios-instance', () => ({ AXIOS_INSTANCE: { get: vi.fn() } }))
vi.mock('../../hooks/use-offered-media-types', () => ({ useOfferedMediaTypes: () => offered.types }))
vi.mock('@/features/reading/hooks/use-reading-kinds', () => ({ useReadingKinds: () => offered.reads }))
vi.mock('@/shared/api-client/gen/endpoints', () => ({
  bookIndex: vi.fn(),
  useGetAlbumIndex: () => ({ data: { data: [] } }),
  useGetArtistIndex: () => ({ data: { data: [] } }),
  useGetSongIndex: () => ({ data: { data: [] } }),
}))

const get = vi.mocked(AXIOS_INSTANCE.get)

beforeEach(() => {
  Element.prototype.scrollIntoView = vi.fn()
  offered.types = ['music', 'ebooks']
  offered.reads = { issues: true, books: false }
  get.mockImplementation(async url => ({
    data: pageOf<unknown>(url === '/api/reading/issues' ? [anIssueOf('2026-12-17')] : [aPublication()]),
  }))
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

function openSpotlight() {
  const user = userEvent.setup()
  const { router } = renderAt('/', [
    { path: '/', element: <SpotlightOverlay /> },
    { path: '*', element: <p>Another page</p> },
  ])

  return { router, search: (words: string) => user.keyboard(`{Control>}k{/Control}${words}`), user }
}

it('opens an issue that the server found under another language and spelling', async () => {
  const { router, search, user } = openSpotlight()
  await search('harbour 17. dezember')

  await user.click(await screen.findByRole('option', { name: new RegExp(`^Harbour Weekly ?${dayName('2026-12-17')}$`) }))

  expect(router.state.location.pathname).toBe('/reading/issues/2026-12-17')
  expect(get).toHaveBeenLastCalledWith('/api/reading/issues', expect.objectContaining({
    params: { q: 'harbour 17. dezember', limit: 5 },
  }))
})

it('shows the story of a comic that was found by it', async () => {
  get.mockImplementation(async url => ({
    data: pageOf<unknown>(url === '/api/reading/issues'
      ? [aComic('night', { number: 12, year: 2019, name: 'The Long Night' })]
      : []),
  }))
  const { search } = openSpotlight()
  await search('long night')

  expect(await screen.findByRole('option', { name: /^Sample Tales ?No\. 12, 2019 · The Long Night$/ })).toBeInTheDocument()
})

it('opens the page of a book, and asks for no issues of a member who has books alone', async () => {
  offered.reads = { issues: false, books: true }
  vi.mocked(bookIndex).mockResolvedValue(pageOf([aPrintedBook('lighthouse')]))
  const { router, search, user } = openSpotlight()
  await search('fyr')
  await user.click(await screen.findByRole('option', { name: /^Fyrmesteren ?Ghita Nørby$/ }))

  expect(router.state.location.pathname).toBe('/reading/books/lighthouse')
  expect(bookIndex).toHaveBeenLastCalledWith(expect.objectContaining({ q: 'fyr' }), expect.anything())
  expect(get).not.toHaveBeenCalled()
})

it('opens a title from the keyboard', async () => {
  const { router, search, user } = openSpotlight()
  await search('harbour')
  await screen.findByRole('option', { name: 'Harbour Weekly' })

  await user.keyboard('{Enter}')

  expect(router.state.location.pathname).toBe('/reading/publications/harbour')
})

it('opens an audiobook that the server found by its narrator', async () => {
  offered.types = ['music', 'audiobooks']
  get.mockResolvedValue({ data: pageOf([aBook()]) })
  const { router, search, user } = openSpotlight()
  await search('dirch passer')

  await user.click(await screen.findByRole('option', { name: /^Salt Road ?Bodil Kjer$/ }))

  expect(router.state.location.pathname).toBe('/audiobooks/books/salt-road')
  expect(get.mock.calls.map(([url]) => url)).toEqual(['/api/audiobooks'])
  expect(get).toHaveBeenCalledWith('/api/audiobooks', expect.objectContaining({ params: { q: 'dirch passer', limit: 5 } }))
})

it('opens an episode or its show', async () => {
  offered.types = ['music', 'podcasts']
  get.mockImplementation(async url => ({
    data: pageOf<unknown>(url === '/api/podcasts/shows' ? [aShow()] : [anEpisode()]),
  }))
  const { router, search, user } = openSpotlight()
  await search('harbour')

  expect(await screen.findByRole('option', { name: /^Harbour Talk ?Show$/ })).toBeInTheDocument()
  await user.click(screen.getByRole('option', { name: /^The old pier ?Harbour Talk$/ }))

  expect(router.state.location.pathname).toBe('/podcasts/episodes/old-pier')
})

it('asks for no titles, audiobooks or podcasts while the member has no such library', async () => {
  offered.types = ['music']
  const { search } = openSpotlight()
  await search('harbour')

  expect(await screen.findByText(/^No results for/)).toBeInTheDocument()
  expect(get).not.toHaveBeenCalled()
})
