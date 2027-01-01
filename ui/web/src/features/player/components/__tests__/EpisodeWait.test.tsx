import { act, cleanup, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import '@/shared/i18n'
import { spokenControls } from '../../services/spoken-controls'
import { usePlayerStore } from '../../stores/player-store'
import { useSpokenStore, type EpisodeWait } from '../../stores/spoken-store'
import { NowPlayingBar } from '../NowPlayingBar'

vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))
vi.mock('@/features/session/components/PlaybackDestinationSelector', () => ({ PlaybackDestinationSelector: () => null }))
vi.mock('@/features/session/components/UnansweredDevice', () => ({ UnansweredDevice: () => null }))
vi.mock('@/features/party/components/PartyInviteButton', () => ({ PartyInviteButton: () => null }))

const TOO_SLOW = "The publisher's server is too slow."
const song = { publicId: 'five', title: 'The fifth song', available: true }

const line = () => screen.queryByRole('group', { name: 'Episode on its way' })
const region = () => document.querySelector('span[aria-live="polite"][aria-atomic="true"]')
const tell = (wait: EpisodeWait | null) => act(() => useSpokenStore.getState().showWait(wait))

function renderBar() {
  render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter>
        <main><h1>Podcasts</h1></main>
        <NowPlayingBar />
      </MemoryRouter>
    </QueryClientProvider>,
  )

  return userEvent.setup()
}

/** Ends the wait as the controls do. */
const ends = () => vi.fn(async () => useSpokenStore.getState().showWait(null))

beforeEach(() => usePlayerStore.setState({ queue: [song], currentIndex: 0, currentTrack: song }))

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
  useSpokenStore.setState(useSpokenStore.getInitialState(), true)
  usePlayerStore.setState(usePlayerStore.getInitialState(), true)
  useContextPanelStore.getState().setYieldsRoom(false)
})

describe('the wait for the file of an episode', () => {
  it('stands above the bar, whose song stays in reach, with the percentage once it is known', () => {
    renderBar()
    expect(line()).toBeNull()
    tell({ state: 'getting', percent: null })
    expect(line()).toHaveTextContent(/^Getting the episode…Cancel$/)
    tell({ state: 'getting', percent: 42 })

    expect(line()).toHaveTextContent('Getting the episode… 42%')
    expect(screen.getByText('The fifth song')).toBeInTheDocument()
    tell(null)
    expect(line()).toBeNull()
  })

  it('is announced when it begins and ends, from a region that was there before, and not with each percent', () => {
    renderBar()
    const before = region()
    expect(before).toBeEmptyDOMElement()
    tell({ state: 'getting', percent: 42 })
    expect(region()).toBe(before)
    expect(before).toHaveTextContent(/^Getting the episode…$/)

    tell({ state: 'here' })
    expect(within(before as HTMLElement).getByText('The episode is here.')).toBeInTheDocument()
    expect(within(before as HTMLElement).getByText('Getting the episode…')).toHaveAttribute('aria-hidden', 'true')
    tell({ state: 'failed', message: TOO_SLOW })
    expect(before).toHaveTextContent(new RegExp(`^${TOO_SLOW}$`))
  })

  it('can be ended by keyboard, which leaves the focus at the controls', async () => {
    const endStart = vi.spyOn(spokenControls, 'endStart').mockImplementation(ends())
    const user = renderBar()
    tell({ state: 'getting', percent: 42 })
    screen.getByRole('button', { name: 'Cancel' }).focus()
    await user.keyboard('{Enter}')

    expect(endStart).toHaveBeenCalledOnce()
    expect(line()).toBeNull()
    expect(screen.getByRole('button', { name: 'Play' })).toHaveFocus()
  })

  it('leaves the focus at the heading of the page when nothing is in the player', async () => {
    usePlayerStore.setState({ queue: [], currentIndex: -1, currentTrack: null })
    vi.spyOn(spokenControls, 'endStart').mockImplementation(ends())
    const user = renderBar()
    tell({ state: 'getting', percent: null })
    await user.click(screen.getByRole('button', { name: 'Cancel' }))

    expect(screen.getByRole('heading', { name: 'Podcasts' })).toHaveFocus()
  })

  it('says why the episode does not come, and keeps the focus on the button of another try', async () => {
    const tryAgain = vi.spyOn(spokenControls, 'tryAgain')
      .mockImplementation(async () => useSpokenStore.getState().showWait({ state: 'getting', percent: null }))
    const user = renderBar()
    tell({ state: 'failed', message: TOO_SLOW })
    expect(line()).toHaveTextContent(TOO_SLOW)
    screen.getByRole('button', { name: 'Try again' }).focus()
    await user.keyboard('{Enter}')

    expect(tryAgain).toHaveBeenCalledOnce()
    expect(screen.getByRole('button', { name: 'Cancel' })).toHaveFocus()
  })

  it('goes with Dismiss after it failed', async () => {
    const closeFailure = vi.spyOn(spokenControls, 'closeFailure')
      .mockImplementation(() => useSpokenStore.getState().showWait(null))
    const user = renderBar()
    tell({ state: 'failed', message: TOO_SLOW })
    await user.click(screen.getByRole('button', { name: 'Dismiss' }))

    expect(closeFailure).toHaveBeenCalledOnce()
    expect(line()).toBeNull()
    expect(screen.getByRole('button', { name: 'Play' })).toHaveFocus()
  })

  it('is announced alone while a page has the room of the bar', () => {
    renderBar()
    act(() => useContextPanelStore.getState().setYieldsRoom(true))
    tell({ state: 'getting', percent: 42 })

    expect(line()).toBeNull()
    expect(screen.queryByRole('button', { name: 'Cancel' })).toBeNull()
    expect(region()).toHaveTextContent(/^Getting the episode…$/)
  })
})
