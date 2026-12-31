import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { createRef } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { noticesGone } from '../../../../tests/notices'
import { UnansweredDevice } from '../components/UnansweredDevice'
import { Toaster } from '@/shared/components/ui/sonner'
import { PLAYBACK_CONNECTION_KEY, PLAYBACK_SESSION_KEY, registerPlaybackCoordinator, type PlaybackConnection, type PlaybackSessionCoordinator } from '../services/playback-session-coordinator'

vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))

interface Case {
  kitchen?: { available?: boolean; kind?: string } | null
  active?: string | null
  transfer?: { state: string } | null
  connection?: Partial<PlaybackConnection>
}

let unregister: (() => void) | undefined
afterEach(async () => {
  await noticesGone()
  unregister?.()
  unregister = undefined
})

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
  const playButton = createRef<HTMLButtonElement>()
  render(<QueryClientProvider client={client}><UnansweredDevice playButton={playButton} /><button ref={playButton}>Pause</button><Toaster /></QueryClientProvider>)
  // The cache tells its readers in a later task.
  const change = (next: object) => act(async () => {
    client.setQueryData(PLAYBACK_SESSION_KEY, next)
    await new Promise(resolve => { setTimeout(resolve, 0) })
  })
  return { override, answer: () => change(session(true)), lose: () => change(session(false)),
    release: () => change({ ...session(false), activeIncarnationId: null }) }
}
const notice = () => screen.queryByRole('group', { name: 'Playback on another device' })
const region = () => document.querySelector('span[aria-live="polite"]')

describe('a device that does not answer', () => {
  it('is named at the controls, with the way to end its hold, until it answers', async () => {
    const { answer } = show()
    expect(notice()).toHaveTextContent('Kitchen does not answer. It may still be playing.')
    expect(screen.getByRole('button', { name: 'Play here anyway' })).toBeEnabled()

    await answer()

    expect(notice()).toBeNull()
  })

  it('is read out from a region that was there before it', async () => {
    const { lose } = show({ kitchen: { available: true } })
    const before = region()
    expect(before).toBeEmptyDOMElement()

    await lose()

    expect(before).toHaveTextContent('Kitchen does not answer. It may still be playing.')
    expect(before).not.toHaveTextContent('Play here anyway')
    expect(region()).toBe(before)
  })

  it('is spoken of as the other device when it is no longer listed', () => {
    show({ kitchen: null })
    expect(notice()).toHaveTextContent('The other device does not answer.')
    expect(screen.getByRole('button', { name: 'Play here anyway' })).toBeInTheDocument()
  })

  it('can be closed when its hold cannot be ended, and comes again when it goes again', async () => {
    const { answer, lose } = show({ kitchen: { kind: 'cast' } })
    expect(notice()).toHaveTextContent('Kitchen does not answer.')
    expect(screen.queryByRole('button', { name: 'Play here anyway' })).toBeNull()

    fireEvent.click(screen.getByRole('button', { name: 'Dismiss' }))
    expect(notice()).toBeNull()
    expect(screen.getByRole('button', { name: 'Pause' })).toHaveFocus()

    await answer()
    await lose()
    expect(notice()).toHaveTextContent('Kitchen does not answer.')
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
    expect(notice()).toBeNull()
  })

  it('leaves the focus on the play button once its hold has ended', async () => {
    let accept!: () => void
    const { release } = show({}, vi.fn(() => new Promise<void>(resolve => { accept = resolve })))
    const button = screen.getByRole('button', { name: 'Play here anyway' })
    act(() => { button.focus() })
    fireEvent.click(button)
    await release()
    expect(notice()).toBeNull()

    accept()

    await waitFor(() => expect(screen.getByRole('button', { name: 'Pause' })).toHaveFocus())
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

    expect(await screen.findByText('Playback revision conflict.')).toBeInTheDocument()
    expect(button).toBeEnabled()
  })
})
