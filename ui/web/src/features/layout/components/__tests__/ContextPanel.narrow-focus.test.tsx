import { act, cleanup, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { ThemeProvider } from 'styled-components'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { notificationApi, type NotificationItem } from '@/features/notification/api/notification-api'
import { NotificationReader } from '@/features/notification/components/NotificationReader'
import { useNotificationStore } from '@/features/notification/stores/notification-store'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { useKeyboardShortcuts } from '@/shared/hooks/use-keyboard-shortcuts'
import { resolveTheme } from '@/shared/theme/resolve-theme'
import { useContextPanelSelection } from '../../hooks/use-context-panel-selection'
import { useContextPanelStore } from '../../stores/context-panel-store'
import { useMediaModeStore } from '../../stores/media-mode-store'
import { ContextPanel } from '../ContextPanel'
import { SidebarPinnedFooter } from '../SidebarPinnedFooter'

vi.mock('@/features/notification/api/notification-api', () => ({
  notificationApi: {
    list: vi.fn(),
    unreadCount: vi.fn(),
    markRead: vi.fn(),
    markAllRead: vi.fn(),
  },
}))
vi.mock('@/shared/live/transport', () => ({
  authenticatedTransport: {
    retain: () => () => {},
    subscribe: () => () => {},
    isConnected: () => false,
  },
}))
vi.mock('@/features/layout/components/QueueTab', () => ({ QueueTab: () => <p>Play queue</p> }))
vi.mock('@/features/layout/components/LyricsTab', () => ({ LyricsTab: () => <p>Song lyrics</p> }))
vi.mock('@/features/layout/components/DetailsTab', () => ({ DetailsTab: () => <p>Track details</p> }))
vi.mock('@/features/layout/components/PlayerBar', () => ({ PlayerBar: () => null }))

const initialPlayer = usePlayerStore.getState()

const notification: NotificationItem = {
  publicId: 'narrowPanelAlert01',
  category: 'media_changes',
  eventType: 'library.scan.completed',
  title: 'Music library scan finished',
  body: null,
  parameters: null,
  party: null,
  podcast: null,
  isRead: false,
  createdAt: '2026-11-01T10:00:00Z',
}

/** Answers `matchMedia` for a window of the width; only max-width queries match. */
function setWindowWidth(width: number) {
  vi.stubGlobal('matchMedia', (query: string) => {
    const limit = /max-width:\s*(\d+)px/.exec(query)
    return {
      matches: limit !== null && width <= Number(limit[1]),
      media: query,
      onchange: null,
      addEventListener: () => undefined,
      removeEventListener: () => undefined,
      addListener: () => undefined,
      removeListener: () => undefined,
      dispatchEvent: () => false,
    }
  })
}

function PlayingTrackSelection() {
  useContextPanelSelection()
  useKeyboardShortcuts()
  return null
}

function UserControls() {
  const setActiveTab = useContextPanelStore((state) => state.setActiveTab)
  const setSelectedItem = useContextPanelStore((state) => state.setSelectedItem)
  return (
    <>
      <button type="button" onClick={() => setActiveTab('queue')}>
        Show the queue
      </button>
      <button type="button" onClick={() => setSelectedItem({ type: 'album', publicId: 'narrowPanelAlbum1' })}>
        Show the album
      </button>
    </>
  )
}

function renderShell() {
  const client = new QueryClient({
    defaultOptions: {
      queries: { retry: false },
      mutations: { retry: false },
    },
  })
  render(
    <ThemeProvider theme={resolveTheme('dark', 'violet')}>
      <QueryClientProvider client={client}>
        <MemoryRouter>
          <NotificationReader>
            <SidebarPinnedFooter collapsed />
          </NotificationReader>
          <UserControls />
          <ContextPanel />
          <PlayingTrackSelection />
        </MemoryRouter>
      </QueryClientProvider>
    </ThemeProvider>,
  )
  return userEvent.setup()
}

function play(publicId: string) {
  act(() => {
    usePlayerStore.setState({ currentTrack: { publicId, title: publicId, available: true } })
  })
}

const closeButton = () => screen.getByRole('button', { name: 'Close context panel' })
const notificationPane = () => screen.queryByRole('dialog', { name: 'Notifications' })

async function openNotificationsByKeyboard(user: ReturnType<typeof userEvent.setup>) {
  const bell = await screen.findByRole('button', { name: '1 unread notification' })
  act(() => bell.focus())
  await user.keyboard('{Enter}')
  const markAll = await screen.findByRole('button', { name: 'Mark all read' })
  expect(markAll).toHaveFocus()
  return markAll
}

beforeEach(() => {
  localStorage.clear()
  setWindowWidth(390)
  vi.mocked(notificationApi.list).mockResolvedValue({ data: [notification], nextCursor: null })
  vi.mocked(notificationApi.unreadCount).mockResolvedValue(1)
  useNotificationStore.getState().resetForPrincipal()
  useMediaModeStore.setState({ activeMedia: 'music' })
  usePlayerStore.setState(initialPlayer, true)
  useContextPanelStore.setState(useContextPanelStore.getInitialState(), true)
})

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
  vi.resetAllMocks()
})

describe('the context panel on a narrow screen', () => {
  it('opens for the playing track without taking focus from an open notification pane before the saved layout is read', async () => {
    const user = renderShell()
    const markAll = await openNotificationsByKeyboard(user)

    play('narrowPanelSong1')

    expect(closeButton()).toBeVisible()
    expect(useContextPanelStore.getState().selectedItem).toEqual({ type: 'song', publicId: 'narrowPanelSong1' })
    expect(notificationPane()).toBeVisible()
    expect(markAll).toHaveFocus()
  })

  it('opens for the next track without taking focus from an open notification pane after the saved layout is read', async () => {
    useContextPanelStore.setState({ layoutPreferencesRead: true })
    const user = renderShell()
    play('narrowPanelSong1')
    await user.click(closeButton())
    const markAll = await openNotificationsByKeyboard(user)

    play('narrowPanelSong2')

    expect(screen.getByRole('tab', { name: 'Details' })).toHaveAttribute('aria-selected', 'true')
    expect(closeButton()).toBeVisible()
    expect(notificationPane()).toBeVisible()
    expect(markAll).toHaveFocus()
  })

  it.each(['Show the queue', 'Show the album'])('moves focus to the close button when the user opens it with "%s", and Escape returns it', async (name) => {
    const user = renderShell()
    const opener = screen.getByRole('button', { name })

    await user.click(opener)

    expect(closeButton()).toHaveFocus()
    await user.keyboard('{Escape}')
    expect(screen.queryByRole('button', { name: 'Close context panel' })).not.toBeInTheDocument()
    expect(opener).toHaveFocus()
  })

  it('moves focus in when the user presses q on a panel that opened by itself', async () => {
    const user = renderShell()
    const opener = screen.getByRole('button', { name: 'Show the queue' })
    act(() => opener.focus())
    play('narrowPanelSong1')
    expect(opener).toHaveFocus()

    await user.keyboard('q')

    expect(closeButton()).toHaveFocus()
    await user.keyboard('{Escape}')
    expect(opener).toHaveFocus()
  })

  it('leaves focus where it is when a panel that opened by itself closes', () => {
    renderShell()
    const opener = screen.getByRole('button', { name: 'Show the queue' })
    act(() => opener.focus())
    play('narrowPanelSong1')
    const other = screen.getByRole('button', { name: 'Show the album' })
    act(() => other.focus())

    act(() => useContextPanelStore.getState().setOpen(false))

    expect(screen.queryByRole('button', { name: 'Close context panel' })).not.toBeInTheDocument()
    expect(other).toHaveFocus()
  })

  it('leaves focus alone when a panel the user opened and closed reopens by itself', async () => {
    useContextPanelStore.setState({ layoutPreferencesRead: true })
    const user = renderShell()
    const opener = screen.getByRole('button', { name: 'Show the queue' })
    await user.click(opener)
    await user.keyboard('{Escape}')
    expect(opener).toHaveFocus()
    const other = screen.getByRole('button', { name: 'Show the album' })
    act(() => other.focus())

    play('narrowPanelSong1')

    expect(closeButton()).toBeVisible()
    expect(other).toHaveFocus()
  })

  it('keeps focus on a tab the user chooses inside the open panel', async () => {
    const user = renderShell()
    await user.click(screen.getByRole('button', { name: 'Show the queue' }))

    await user.click(screen.getByRole('tab', { name: 'Lyrics' }))

    expect(screen.getByRole('tab', { name: 'Lyrics' })).toHaveFocus()
    await waitFor(() => expect(screen.getByText('Song lyrics')).toBeVisible())
  })
})

describe('the context panel on a wide screen', () => {
  it('takes no focus when the user opens it', async () => {
    setWindowWidth(1280)
    const user = renderShell()
    const opener = screen.getByRole('button', { name: 'Show the queue' })
    act(() => useContextPanelStore.getState().setOpen(false))

    await user.click(opener)

    expect(closeButton()).toBeVisible()
    expect(opener).toHaveFocus()
  })
})
