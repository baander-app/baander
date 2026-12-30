import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { UnansweredDevice } from '../components/UnansweredDevice'
import { PLAYBACK_CONNECTION_KEY, PLAYBACK_SESSION_KEY, registerPlaybackCoordinator, type PlaybackConnection, type PlaybackSessionCoordinator } from '../services/playback-session-coordinator'

vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))

interface Case {
  kitchen?: { available?: boolean; kind?: string } | null
  active?: string | null
  transfer?: { state: string } | null
  connection?: Partial<PlaybackConnection>
}

let unregister: (() => void) | undefined
afterEach(() => { unregister?.(); unregister = undefined })

function show({ kitchen = {}, active = 'kitchen-tab', transfer = null, connection = {} }: Case = {}, override = vi.fn(async () => {})) {
  unregister = registerPlaybackCoordinator({ override } as unknown as PlaybackSessionCoordinator)
  const client = new QueryClient()
  client.setQueryData(PLAYBACK_CONNECTION_KEY, { connected: true, error: null, endpoint: { destinationId: 'local', incarnationId: 'local-tab', epoch: 1 }, ...connection })
  const session = (available: boolean) => ({
    media: { kind: 'song', publicId: 'held-song' }, queue: ['held-song'], position: 77, observedState: 'unknown', activeIncarnationId: active, transfer,
    destinations: [
      { destinationId: 'local', incarnationId: 'local-tab', name: 'Local browser', kind: 'browser', available: active !== 'local-tab', capabilities: ['song'] },
      ...(kitchen ? [{ destinationId: 'kitchen', incarnationId: 'kitchen-tab', name: 'Kitchen', kind: 'browser', capabilities: ['song'], ...kitchen, available }] : []),
    ],
  })
  client.setQueryData(PLAYBACK_SESSION_KEY, session(kitchen?.available ?? false))
  render(<QueryClientProvider client={client}><UnansweredDevice /></QueryClientProvider>)
  return { override, answer: () => { act(() => { client.setQueryData(PLAYBACK_SESSION_KEY, session(true)) }) } }
}

describe('a device that does not answer', () => {
  it('is named at the controls, with the way to end its hold, until it answers', async () => {
    const { answer } = show()
    expect(screen.getByRole('status')).toHaveTextContent('Kitchen does not answer. It may still be playing.')
    expect(screen.getByRole('button', { name: 'Play here anyway' })).toBeEnabled()

    answer()

    await waitFor(() => expect(screen.queryByRole('status')).toBeNull())
  })

  it('is spoken of as the other device when it is no longer listed', () => {
    show({ kitchen: null })
    expect(screen.getByRole('status')).toHaveTextContent('The other device does not answer.')
    expect(screen.getByRole('button', { name: 'Play here anyway' })).toBeInTheDocument()
  })

  it('has no button when it does not run the player of Bånder', () => {
    show({ kitchen: { kind: 'cast' } })
    expect(screen.getByRole('status')).toHaveTextContent('Kitchen does not answer.')
    expect(screen.queryByRole('button')).toBeNull()
  })

  it.each([
    ['the device is there', { kitchen: { available: true } }],
    ['nothing plays', { active: null }],
    ['this page has playback', { active: 'local-tab' }],
    ['playback moves to another device', { transfer: { state: 'preparing' } }],
    ['this page has no connection', { connection: { connected: false } }],
    ['this page looks for its own playback of before', { connection: { localRecovery: { status: 'recovering', message: 'Checking previous local playback…' } } }],
  ] as [string, Case][])('is not mentioned while %s', (_case, held) => {
    show(held)
    expect(screen.queryByRole('status')).toBeNull()
  })

  it('is asked for once, and says why it stays', async () => {
    let refuse!: (reason: Error) => void
    const { override } = show({}, vi.fn(() => new Promise<void>((_, reject) => { refuse = reject })))
    const button = screen.getByRole('button', { name: 'Play here anyway' })
    fireEvent.click(button)
    expect(button).toBeDisabled()
    fireEvent.click(button)
    expect(override).toHaveBeenCalledOnce()

    refuse(new Error('Playback revision conflict.'))

    expect(await screen.findByRole('alert')).toHaveTextContent('Playback revision conflict.')
    expect(button).toBeEnabled()
  })
})
