import { describe, it, expect, vi, beforeEach } from 'vitest'
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ThemeProvider as SCTypedThemeProvider } from 'styled-components'
import { resolveTheme } from '@/shared/theme/resolve-theme'
import { Sidebar } from '@/features/layout/components/Sidebar'
import { useSidebarStore } from '@/features/layout/stores/sidebar-store'
import { useMediaModeStore } from '@/features/layout/stores/media-mode-store'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { NotificationReader } from '@/features/notification/components/NotificationReader'

const testTheme = resolveTheme('dark', 'violet')

vi.mock('@/features/notification/api/notification-api', () => ({ notificationApi: {
  list: vi.fn(async () => ({ data: [], nextCursor: null })),
  unreadCount: vi.fn(async () => 0),
} }))

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn().mockResolvedValue({ data: { data: [] } }) },
}))

// Mock sidebar config hook — schemas are used instead of flat items
vi.mock('@/features/layout/hooks/use-sidebar-config', () => ({
  useSidebarConfig: () => ({ isLoading: false }),
}))

function renderSidebar(initialPath = '/') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } })
  return render(
    <QueryClientProvider client={client}>
      <SCTypedThemeProvider theme={testTheme}>
        <MemoryRouter initialEntries={[initialPath]}>
          <NotificationReader><Sidebar /></NotificationReader>
        </MemoryRouter>
      </SCTypedThemeProvider>
    </QueryClientProvider>,
  )
}

beforeEach(() => {
  localStorage.clear()
  vi.mocked(AXIOS_INSTANCE.get).mockReset().mockResolvedValue({ data: { data: [] } })
  useMediaModeStore.setState({ activeMedia: 'music' })
  useSidebarStore.setState({
    isEditorOpen: false,
  })
})

describe('Sidebar', () => {
  it('forwards pending Recents to its renderer before showing an actual empty history', async () => {
    let finish!: (value: unknown) => void
    vi.mocked(AXIOS_INSTANCE.get).mockReturnValueOnce(new Promise(resolve => { finish = resolve }))
    renderSidebar()
    expect(screen.queryByText('Nothing played yet')).toBeNull()
    expect(screen.getByText('Loading recent items…')).toBeVisible()
    await act(async () => { finish({ data: { data: [] } }) })
    expect(await screen.findByText('Nothing played yet')).toBeVisible()
  })

  it('renders the Bånder logo', () => {
    renderSidebar()
    expect(screen.getByText('Bånder')).toBeVisible()
  })

  it('renders the search input', () => {
    renderSidebar()
    expect(screen.getByPlaceholderText('Search...')).toBeVisible()
  })

  const mediaTabs = () => within(screen.getByRole('tablist', { name: 'Media type' }))
    .getAllByRole('tab')
    .map((tab) => tab.dataset.testid)

  it('offers all seven media types to a member with a library of each, Audiobooks beside Podcasts', async () => {
    const libraries = ['podcast', 'audiobook', 'publication'].map((type) => ({ publicId: type, name: type, type }))
    vi.mocked(AXIOS_INSTANCE.get).mockImplementation(async (url) => ({
      data: { data: url === '/api/libraries' ? libraries : [] },
    }))
    renderSidebar()
    expect(await screen.findByRole('tab', { name: 'Audiobooks' })).toBeVisible()
    expect(mediaTabs()).toEqual([
      'media-tab-music',
      'media-tab-movies',
      'media-tab-tv',
      'media-tab-podcasts',
      'media-tab-audiobooks',
      'media-tab-concerts',
      'media-tab-ebooks',
    ])
  })

  it('leaves out what a member has no library for', async () => {
    renderSidebar()
    await waitFor(() => expect(AXIOS_INSTANCE.get).toHaveBeenCalledWith('/api/libraries', expect.anything()))
    expect(mediaTabs()).toEqual(['media-tab-music', 'media-tab-movies', 'media-tab-tv', 'media-tab-concerts'])
  })

  it('marks music as selected by default', () => {
    renderSidebar()
    expect(screen.getByTestId('media-tab-music')).toHaveAttribute('aria-selected', 'true')
  })

  it('renders section headers from active schema', () => {
    renderSidebar()
    expect(screen.getByText('Quick Jump')).toBeVisible()
    expect(screen.getByText('Library')).toBeVisible()
  })

  it('renders nav items as links', () => {
    renderSidebar()
    const albumsLink = screen.getByRole('link', { name: /albums/i })
    expect(albumsLink).toBeVisible()
    expect(albumsLink).toHaveAttribute('href', '/music/albums')
  })

  it('renders the pinned footer without a band to customize the sidebar', () => {
    renderSidebar()
    expect(screen.getByRole('link', { name: 'Settings' })).toBeVisible()
    expect(screen.queryByRole('link', { name: 'Equalizer' })).toBeNull()
    expect(screen.queryByRole('button', { name: /customize/i })).toBeNull()
  })

  it('names its landmarks', () => {
    renderSidebar()
    const sidebar = within(screen.getByRole('complementary', { name: 'Sidebar' }))
    expect(sidebar.getByRole('navigation', { name: 'Music' })).toBeVisible()
    expect(sidebar.getByRole('navigation', { name: 'Settings and notifications' })).toBeVisible()
  })

  it('says whether the navigation is open', () => {
    renderSidebar()
    const toggle = screen.getByRole('button', { name: 'Expand navigation', hidden: true })
    expect(toggle).toHaveAttribute('aria-expanded', 'false')
    fireEvent.click(toggle)
    expect(toggle).toHaveAttribute('aria-expanded', 'true')
    expect(toggle).toHaveAccessibleName('Collapse navigation')
  })

  it('switches media type on tab click', async () => {
    const user = userEvent.setup()
    renderSidebar()
    await user.click(screen.getByTestId('media-tab-movies'))
    expect(screen.getByTestId('media-tab-movies')).toHaveAttribute('aria-selected', 'true')
    // Sidebar should now show Movies sections
    expect(screen.getByText('Directors')).toBeVisible()
  })

  it('renders panel_action items as buttons', () => {
    // Set a schema with a panel_action item
    const schema = useSidebarStore.getState().schemas.music
    const modifiedSchema = {
      ...schema,
      sections: [
        {
          ...schema.sections[0],
          items: [
            { id: 'test-panel', type: 'panel_action' as const, label: 'Open Queue', icon: 'list', config: { tab: 'queue' } },
          ],
        },
      ],
    }
    useSidebarStore.getState().setSchema('music', modifiedSchema)
    renderSidebar()
    expect(screen.getByRole('button', { name: /open queue/i })).toBeVisible()
  })
})
