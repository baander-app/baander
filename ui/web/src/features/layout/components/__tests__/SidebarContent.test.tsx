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

function renderContent() {
  render(<MemoryRouter><SidebarContent /></MemoryRouter>)
}

const yours = () => within(screen.getByRole('group', { name: 'Yours' }))

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
  useAuthStore.setState(initialAuth, true)
  useMediaModeStore.setState({ activeMedia: 'music' })
  useSidebarStore.getState().resetForPrincipal()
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
