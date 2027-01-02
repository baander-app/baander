import { cleanup, render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { SidebarContent } from '../SidebarContent'
import { ALL_SCHEMAS } from '../../schemas'
import { MEDIA_TYPES, useMediaModeStore } from '../../stores/media-mode-store'
import { useSidebarStore } from '../../stores/sidebar-store'

vi.mock('@/features/library/hooks/use-libraries', () => ({
  useLibraries: () => ({ data: [{ publicId: 'orbit', name: 'Orbit' }] }),
}))
vi.mock('../../hooks/use-recent-items', () => ({
  useRecentItems: () => ({ items: [], isLoading: false }),
}))

const initialAuth = useAuthStore.getState()

function signIn(guest: boolean) {
  useAuthStore.setState({
    user: { publicId: 'member', guest, roles: [] } as unknown as typeof initialAuth.user,
  })
}

function renderContent(route = '/') {
  render(<MemoryRouter initialEntries={[route]}><SidebarContent /></MemoryRouter>)
}

const yours = () => within(screen.getByRole('group', { name: 'Yours' }))

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
  useAuthStore.setState(initialAuth, true)
  useMediaModeStore.setState({ activeMedia: 'music' })
  useSidebarStore.getState().resetForPrincipal()
})

describe('the current entry', () => {
  it.each([
    ['music', '/music', 'Home'],
    ['music', '/music/browse', 'Browse'],
    ['music', '/music/albums', 'Albums'],
    ['music', '/music/albums/arrival', 'Albums'],
    ['movies', '/movies', 'Home'],
    ['movies', '/movies/browse', 'All Movies'],
    ['movies', '/movies/browse?genre=drama', 'All Movies'],
    ['movies', '/movies/directors/agnes-varda', 'Directors'],
    ['movies', '/movies/cleo-from-5-to-7', 'Home'],
    ['tv', '/tv', 'Home'],
    ['tv', '/tv/browse', 'Browse'],
    ['tv', '/tv/shows', 'Shows'],
    ['tv', '/tv/shows?library=orbit', 'Orbit'],
    ['podcasts', '/podcasts', 'Home'],
    ['podcasts', '/podcasts/shows/harbour-talk', 'All Shows'],
    ['audiobooks', '/audiobooks', 'Home'],
    ['audiobooks', '/audiobooks/books/salt-road', 'All Audiobooks'],
    ['audiobooks', '/audiobooks/authors/Bodil%20Kjer', 'Authors'],
    ['audiobooks', '/audiobooks/series', 'Series'],
    ['ebooks', '/reading', 'Home'],
    ['ebooks', '/reading/publications', 'All Titles'],
    ['ebooks', '/reading/publications/harbour', 'All Titles'],
    ['ebooks', '/reading/bookmarks', 'Bookmarks'],
    ['ebooks', '/reading/issues/spring', 'All Titles'],
    ['music', '/party/rooms', 'Party rooms'],
  ] as const)('is one alone: in %s at %s it is "%s"', (media, route, label) => {
    useMediaModeStore.setState({ activeMedia: media })
    renderContent(route)

    const current = screen.getAllByRole('link').filter((link) => link.hasAttribute('aria-current'))
    expect(current.map((link) => link.textContent)).toEqual([label])
    expect(current[0]).toHaveAttribute('aria-current', 'page')
  })

  it('is none on a page that no entry leads to', () => {
    renderContent('/search?q=orbit')

    expect(screen.getAllByRole('link').filter((link) => link.hasAttribute('aria-current'))).toEqual([])
  })
})

describe('the section "Yours"', () => {
  it.each(MEDIA_TYPES)('links a member to their party rooms in %s, whatever their settings say', (media) => {
    signIn(false)
    useMediaModeStore.setState({ activeMedia: media })
    renderContent()

    expect(yours().getAllByRole('link').map((link) => link.textContent)).toEqual(['Party rooms'])
    expect(yours().getByRole('link', { name: 'Party rooms' })).toHaveAttribute('href', '/party/rooms')
  })

  it('links a guest to their party invitations', () => {
    signIn(true)
    renderContent()

    expect(yours().getByRole('link', { name: 'Party invitations' })).toHaveAttribute('href', '/party/invitations')
    expect(screen.queryByRole('link', { name: 'Party rooms' })).toBeNull()
  })

  it('links to downloads in an app that keeps them', () => {
    vi.stubGlobal('BaanderElectron', { downloads: {} })
    renderContent()

    expect(yours().getByRole('link', { name: 'Downloads' })).toHaveAttribute('href', '/downloads')
  })

  it('stands after the TV libraries and before the recent items', () => {
    useMediaModeStore.setState({ activeMedia: 'tv' })
    renderContent()

    const groups = screen.getAllByRole('group').map((group) => group.getAttribute('aria-labelledby'))
    expect(groups).toEqual([
      'tv-quick-jump-header',
      'tv-library-header',
      'tv-member-libraries-header',
      'tv-yours-header',
      'recent-header',
    ])
  })

  it('has no heading once the member removed its entries', () => {
    const { sections } = ALL_SCHEMAS.music
    useSidebarStore.getState().setSchema('music', {
      mediaType: 'music',
      sections: [...sections.slice(0, -1), { ...sections[sections.length - 1], items: [] }],
    })
    renderContent()

    expect(screen.queryByText('Yours')).toBeNull()
    expect(screen.getByText('Discover')).toBeInTheDocument()
  })
})

describe('what was played last', () => {
  it('is listed for music, and not for books and issues, whose home lists what was begun', () => {
    renderContent()
    expect(screen.getByRole('group', { name: 'Recent' })).toBeInTheDocument()
    cleanup()

    for (const media of ['ebooks', 'audiobooks'] as const) {
      useMediaModeStore.setState({ activeMedia: media })
      renderContent()
      expect(screen.queryByRole('group', { name: 'Recent' })).toBeNull()
      cleanup()
    }
  })
})
