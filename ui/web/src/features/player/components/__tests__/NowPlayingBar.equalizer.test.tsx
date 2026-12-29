import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, cleanup, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, useLocation } from 'react-router-dom'
import { afterEach, expect, it, vi } from 'vitest'
import { NowPlayingBar } from '../NowPlayingBar'
import { usePlayerStore } from '../../stores/player-store'

vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))
vi.mock('@/shared/components/cover-art', () => ({ CoverArt: () => null }))
vi.mock('@/features/party/components/PartyInviteButton', () => ({ PartyInviteButton: () => null }))
vi.mock('@/features/party/components/PartyChip', () => ({ PartyChip: () => null }))

const initialPlayer = usePlayerStore.getInitialState()

function Location() {
  return <output aria-label="Location">{useLocation().pathname}</output>
}

afterEach(() => {
  cleanup()
  usePlayerStore.setState(initialPlayer, true)
})

function renderBar() {
  usePlayerStore.setState({ currentTrack: { publicId: 'song', title: 'Song', available: true } })
  render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter initialEntries={['/music']}>
        <NowPlayingBar />
        <Location />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

it('has a button beside the volume that leads to the equalizer', async () => {
  renderBar()

  await userEvent.click(screen.getByRole('button', { name: 'Equalizer' }))

  expect(screen.getByRole('status', { name: 'Location' })).toHaveTextContent('/equalizer')
})

it('ends the output menu of the music player with the way to the equalizer', async () => {
  const user = userEvent.setup()
  renderBar()

  act(() => screen.getByRole('button', { name: 'Playback destination' }).focus())
  await user.keyboard('{Enter}')
  const items = await screen.findAllByRole('menuitem')
  expect(items.at(-1)).toHaveTextContent('Equalizer')
  expect(items.at(-1)?.previousElementSibling).toHaveAttribute('role', 'separator')

  await user.click(items[items.length - 1])

  expect(screen.getByRole('status', { name: 'Location' })).toHaveTextContent('/equalizer')
})
