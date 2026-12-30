import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { MediaCompatibilityError } from '@/features/player/services/media-delivery'
import { PlaybackDestinationSelector } from '../components/PlaybackDestinationSelector'
import * as castSender from '../services/cast-sender'
import { PLAYBACK_CONNECTION_KEY, PLAYBACK_SESSION_KEY, registerPlaybackCoordinator, type PlaybackConnection, type PlaybackSessionCoordinator } from '../services/playback-session-coordinator'
import { UNCONFIRMED_PLAYBACK_REFUSAL } from '../services/playback-status'
import { useNativeReceiverStore } from '../stores/native-receiver-store'

vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))
function renderSelector(uncertain = false, idle = false, error: string | null = null, compact = false, transferring = false, kind = 'song') {
  const client = new QueryClient()
  client.setQueryData(PLAYBACK_CONNECTION_KEY, { connected: error === null, endpoint: { destinationId: 'local', incarnationId: 'local-tab', epoch: 1 }, error })
  client.setQueryData(PLAYBACK_SESSION_KEY, {
    media: idle ? null : { kind, publicId: 'song' }, activeDestinationId: 'local', activeIncarnationId: 'local-tab', observedState: 'paused',
    destinations: [{ destinationId: 'local', incarnationId: 'local-tab', name: 'Browser', available: true, capabilities: ['song', 'video'] },
      ...(idle ? [{ destinationId: 'remote', incarnationId: 'remote-tab', name: 'Living room', available: true, capabilities: ['song', 'video'] }] : [])],
    transfer: uncertain ? { state: 'uncertain' } : transferring ? { state: 'starting' } : null,
  })
  return render(<QueryClientProvider client={client}><PlaybackDestinationSelector compact={compact} /></QueryClientProvider>)
}

function renderRecoverySelector(active: 'unavailable' | 'available' | 'none', uncertain = false) {
  const client = new QueryClient()
  client.setQueryData(PLAYBACK_CONNECTION_KEY, { connected: true, error: null,
    endpoint: { destinationId: 'local', incarnationId: 'local-tab', epoch: 1 },
    localRecovery: { status: 'recovered', message: 'Previous local playback stopped. Resume when ready.' } })
  client.setQueryData(PLAYBACK_SESSION_KEY, {
    media: { kind: 'song', publicId: 'retained-song' }, queue: ['retained-song'], position: 77,
    activeIncarnationId: active === 'none' ? null : 'legacy-tab', observedState: 'paused',
    destinations: [
      { destinationId: 'local', incarnationId: 'local-tab', name: 'Local browser', available: true, capabilities: ['song'] },
      { destinationId: 'legacy', incarnationId: 'legacy-tab', name: 'Chrome on Linux', available: active === 'available', capabilities: ['song'] },
      { destinationId: 'historic', incarnationId: 'historic-tab', name: 'Old browser', available: false, capabilities: ['song'] },
    ],
    transfer: uncertain ? { state: 'uncertain' } : null,
  })
  return render(<QueryClientProvider client={client}><PlaybackDestinationSelector /></QueryClientProvider>)
}

describe('playback destinations', () => {
  it('lists available targets and identifies unavailable active playback separately', async () => {
    renderRecoverySelector('unavailable')
    const button = screen.getByRole('button', { name: 'Playback destination' })
    expect(button).toHaveTextContent('This browser')
    fireEvent.keyDown(button, { key: 'ArrowDown' })
    expect(await screen.findByRole('menuitem', { name: 'This browser' })).toHaveAttribute('data-disabled')
    expect(screen.queryByRole('menuitem', { name: /Chrome on Linux|Old browser/ })).not.toBeInTheDocument()
    expect(screen.getByRole('status')).toHaveTextContent('Chrome on Linux does not answer. It may still be playing.')
    expect(screen.queryByText('Previous local playback stopped. Resume when ready.')).not.toBeInTheDocument()
  })

  it('does not offer resume after unrelated recovery while a transfer remains uncertain', async () => {
    renderRecoverySelector('available', true)
    fireEvent.keyDown(screen.getByRole('button', { name: 'Playback destination' }), { key: 'ArrowDown' })
    expect(await screen.findByRole('menuitem', { name: 'Check destination stopped' })).toBeInTheDocument()
    expect(screen.queryByText('Previous local playback stopped. Resume when ready.')).not.toBeInTheDocument()
  })

  it('offers resume when recovery has left no active runner or transfer', async () => {
    renderRecoverySelector('none')
    fireEvent.keyDown(screen.getByRole('button', { name: 'Playback destination' }), { key: 'ArrowDown' })
    expect(await screen.findByText('Previous local playback stopped. Resume when ready.')).toBeInTheDocument()
    expect(screen.getByRole('menuitem', { name: 'This browser' })).not.toHaveAttribute('data-disabled')
  })

  it('keeps the destination control available with only the local browser', () => {
    renderSelector()
    expect(screen.getByRole('button', { name: 'Playback destination' })).toBeInTheDocument()
  })

  it('labels the local active destination and exposes keyboard menu semantics', async () => {
    renderSelector()
    const button = screen.getByRole('button', { name: 'Playback destination' })
    fireEvent.keyDown(button, { key: 'ArrowDown' })
    expect(await screen.findByRole('menuitem', { name: 'This browser — Active' })).toHaveAttribute('data-disabled')
  })

  it('has no entry of another player', async () => {
    renderSelector()
    fireEvent.keyDown(screen.getByRole('button', { name: 'Playback destination' }), { key: 'ArrowDown' })
    expect(await screen.findByRole('menuitem', { name: 'This browser — Active' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: 'Equalizer' })).not.toBeInTheDocument()
  })

  it.each([['song', false], ['spoken', true]] as const)('lets a %s be cast, refused: %s', async (kind, refused) => {
    vi.spyOn(castSender, 'supportsCastSender').mockReturnValue(true)
    renderSelector(false, false, null, false, false, kind)
    fireEvent.keyDown(screen.getByRole('button', { name: 'Playback destination' }), { key: 'ArrowDown' })
    const cast = await screen.findByRole('menuitem', { name: 'Cast…' })
    expect(cast.hasAttribute('data-disabled')).toBe(refused)
    expect(screen.queryByText('A Chromecast receiver plays no books or episodes.') !== null).toBe(refused)
    expect(screen.getByRole('menuitem', { name: /This browser/ }).textContent?.includes('Media not supported')).toBe(refused)
  })

  it('allows choosing an available destination before loading media', async () => {
    renderSelector(false, true)
    fireEvent.keyDown(screen.getByRole('button', { name: 'Playback destination' }), { key: 'ArrowDown' })
    expect(await screen.findByRole('menuitem', { name: 'Living room' })).not.toHaveAttribute('data-disabled')
  })

  it('exposes a user retry after playback registration fails', async () => {
    renderSelector(false, false, 'Temporary registration failure')
    fireEvent.keyDown(screen.getByRole('button', { name: 'Playback destination' }), { key: 'ArrowDown' })
    expect(await screen.findByRole('menuitem', { name: 'Retry playback connection' })).not.toHaveAttribute('data-disabled')
  })

  it('announces transfer progress in the compact control', () => {
    renderSelector(false, false, null, true, true)
    const button = screen.getByRole('button', { name: 'Playback destination' })
    expect(button).toHaveAttribute('title', 'Transferring playback…')
    expect(button).toHaveAccessibleDescription('Transferring playback…')
    expect(screen.getByRole('status')).toHaveTextContent('Transferring playback…')
  })

  it('announces uncertainty in the compact control', () => {
    renderSelector(true, false, null, true)
    const button = screen.getByRole('button', { name: 'Playback destination' })
    expect(button).toHaveAttribute('title', 'Playback at the destination is uncertain.')
    expect(button).toHaveAccessibleDescription('Playback at the destination is uncertain.')
    expect(screen.getByRole('status')).toHaveTextContent('uncertain')
  })

  it('keeps uncertain playback distinct from a successful destination switch', async () => {
    renderSelector(true)
    fireEvent.keyDown(screen.getByRole('button', { name: 'Playback destination' }), { key: 'ArrowDown' })
    expect(await screen.findByRole('status')).toHaveTextContent('has not confirmed it stopped')
    expect(screen.getByRole('menuitem', { name: 'Check destination stopped' })).toBeInTheDocument()
  })

  it('offers Safari AirPlay only when the browser has a native receiver picker', async () => {
    useNativeReceiverStore.setState({ supported: true, available: true, wireless: false, targetKind: 'song' })
    try {
      renderSelector()
      fireEvent.keyDown(screen.getByRole('button', { name: 'Playback destination' }), { key: 'ArrowDown' })
      expect(await screen.findByRole('menuitem', { name: 'AirPlay…' })).not.toHaveAttribute('data-disabled')
      expect(screen.getByText(/Open the system AirPlay picker/)).toBeInTheDocument()
      act(() => { useNativeReceiverStore.setState({ wireless: true, targetKind: 'video' }) })
      expect(screen.getByRole('status')).toHaveTextContent('Playing over AirPlay (video)')
      expect(screen.getByRole('status')).toHaveTextContent('do not apply to the receiver')
    } finally {
      useNativeReceiverStore.setState({ supported: false, available: false, wireless: false, targetKind: null })
    }
  })
})

describe('a send to a TV', () => {
  let unregister: (() => void) | undefined
  afterEach(() => { unregister?.(); unregister = undefined })

  /** The menu beside a TV the listener can send to; `transfer` stands for the coordinator's request. */
  function renderWithTv(transfer: (incarnationId: string) => Promise<void>, compact = false) {
    unregister = registerPlaybackCoordinator({ transfer } as unknown as PlaybackSessionCoordinator)
    const client = new QueryClient()
    client.setQueryData(PLAYBACK_CONNECTION_KEY, { connected: true, error: null, endpoint: { destinationId: 'local', incarnationId: 'local-tab', epoch: 1 } })
    client.setQueryData(PLAYBACK_SESSION_KEY, {
      media: { kind: 'video', publicId: 'movie' }, activeDestinationId: 'local', activeIncarnationId: 'local-tab', observedState: 'playing',
      destinations: [
        { destinationId: 'local', incarnationId: 'local-tab', name: 'Browser', kind: 'browser', available: true, capabilities: ['song', 'video'] },
        { destinationId: 'tv', incarnationId: 'tv', name: 'Living room TV', kind: 'tv', available: true, capabilities: ['song', 'video'] },
      ],
      transfer: null,
    })
    render(<QueryClientProvider client={client}><PlaybackDestinationSelector compact={compact} /></QueryClientProvider>)
    return screen.getByRole('button', { name: 'Playback destination' })
  }

  it.each([
    ['declined_at_destination', 'The destination declined.'],
    ['destination_busy', 'The destination is busy.'],
  ])('says why the destination refused the send in the control until the menu opens again: %s', async (reason, message) => {
    const transfer = vi.fn(async () => { throw new MediaCompatibilityError(reason) })
    const button = renderWithTv(transfer)
    fireEvent.keyDown(button, { key: 'ArrowDown' })

    fireEvent.click(await screen.findByRole('menuitem', { name: 'Living room TV' }))

    await waitFor(() => expect(button).toHaveTextContent(message))
    expect(transfer).toHaveBeenCalledWith('tv')
    expect(button).toHaveAttribute('title', message)
    expect(screen.queryByRole('menu')).not.toBeInTheDocument()

    fireEvent.keyDown(button, { key: 'ArrowDown' })
    expect(await screen.findByRole('alert')).toHaveTextContent(message)
    expect(button).not.toHaveTextContent(message)
  })

  it('does not keep the refusal for a device that did not answer once nothing holds playback', async () => {
    const button = renderWithTv(vi.fn(async () => { throw new Error(UNCONFIRMED_PLAYBACK_REFUSAL) }))
    fireEvent.keyDown(button, { key: 'ArrowDown' })

    fireEvent.click(await screen.findByRole('menuitem', { name: 'Living room TV' }))

    await waitFor(() => expect(screen.queryByRole('menu')).not.toBeInTheDocument())
    expect(button).toHaveAttribute('title', 'Playing on Browser')
    expect(button).not.toHaveTextContent(UNCONFIRMED_PLAYBACK_REFUSAL)
  })

  it('announces the refusal in the compact control', async () => {
    const button = renderWithTv(vi.fn(async () => { throw new MediaCompatibilityError('destination_busy') }), true)
    fireEvent.keyDown(button, { key: 'ArrowDown' })

    fireEvent.click(await screen.findByRole('menuitem', { name: 'Living room TV' }))

    await waitFor(() => expect(button).toHaveAccessibleDescription('The destination is busy.'))
    expect(screen.getByRole('status')).toHaveTextContent('The destination is busy.')
  })
})

describe('Play here anyway', () => {
  const consequence = 'Play here anyway ends its hold; if it is still playing, it continues until it reconnects.'
  type Presence = 'unavailable' | 'missing' | 'available'
  interface Held {
    runner?: Presence | null
    transfer?: { state: 'preparing' | 'quiescing' | 'starting' | 'uncertain'; target: Presence } | null
    connection?: Partial<PlaybackConnection>
    /** The held destination that is not a browser; every other one is. */
    notBrowser?: 'runner' | 'target'
    /** The held destination that is a TV. */
    tv?: 'runner' | 'target'
    /** The held destination that is a phone or tablet. */
    mobile?: 'runner' | 'target'
  }
  let unregister: (() => void) | undefined
  afterEach(() => { unregister?.(); unregister = undefined })

  /** The menu, opened, beside a session held as described; `override` stands for the coordinator's request. */
  async function openMenu({ runner = 'unavailable', transfer = null, connection = {}, notBrowser, tv, mobile }: Held = {}, override = vi.fn(async () => {})) {
    unregister = registerPlaybackCoordinator({ override } as unknown as PlaybackSessionCoordinator)
    const client = new QueryClient()
    client.setQueryData(PLAYBACK_CONNECTION_KEY, { connected: true, error: null, endpoint: { destinationId: 'local', incarnationId: 'local-tab', epoch: 1 }, ...connection })
    const destination = (id: 'runner' | 'target', name: string, presence: Presence | null | undefined) => presence && presence !== 'missing'
      ? [{ destinationId: id, incarnationId: `${id}-tab`, name, kind: notBrowser === id ? 'cast' : tv === id ? 'tv' : mobile === id ? 'mobile' : 'browser', available: presence === 'available', capabilities: ['song'] }] : []
    client.setQueryData(PLAYBACK_SESSION_KEY, {
      media: { kind: 'song', publicId: 'held-song' }, queue: ['held-song'], position: 77, observedState: 'unknown',
      activeIncarnationId: runner ? 'runner-tab' : null,
      destinations: [
        { destinationId: 'local', incarnationId: 'local-tab', name: 'Local browser', kind: 'browser', available: true, capabilities: ['song'] },
        ...destination('runner', 'Firefox on Linux', runner),
        ...destination('target', 'Living room', transfer?.target),
      ],
      transfer: transfer ? { state: transfer.state, sourceIncarnationId: runner ? 'runner-tab' : null, targetIncarnationId: 'target-tab' } : null,
    })
    render(<QueryClientProvider client={client}><PlaybackDestinationSelector /></QueryClientProvider>)
    fireEvent.keyDown(screen.getByRole('button', { name: 'Playback destination' }), { key: 'ArrowDown' })
    await screen.findByRole('menu')
    return { override, item: () => screen.queryByRole('menuitem', { name: 'Play here anyway' }) }
  }

  it.each([
    ['the runner is unavailable and no transfer is open', { runner: 'unavailable' }],
    ['the runner is missing from the destination list', { runner: 'missing' }],
    ['a transfer is uncertain and its target is unavailable', { runner: 'available', transfer: { state: 'uncertain', target: 'unavailable' } }],
    ['a transfer without a source is uncertain and its target is missing', { runner: null, transfer: { state: 'uncertain', target: 'missing' } }],
    ['the unavailable runner is a TV', { runner: 'unavailable', tv: 'runner' }],
    ['an uncertain transfer\'s unavailable target is a TV', { runner: 'available', transfer: { state: 'uncertain', target: 'unavailable' }, tv: 'target' }],
    ['the unavailable runner is a phone', { runner: 'unavailable', mobile: 'runner' }],
    ['an uncertain transfer\'s unavailable target is a phone', { runner: 'available', transfer: { state: 'uncertain', target: 'unavailable' }, mobile: 'target' }],
  ] as [string, Held][])('is offered while %s', async (_case, held) => {
    const { item } = await openMenu(held)
    expect(item()).toBeInTheDocument()
    expect(item()).not.toHaveAttribute('data-disabled')
  })

  it.each([
    ['the runner is available', { runner: 'available' }],
    ['nothing is held', { runner: null }],
    ['an uncertain transfer\'s target can still answer', { runner: 'available', transfer: { state: 'uncertain', target: 'available' } }],
    ['a transfer is preparing beside an unavailable runner', { runner: 'unavailable', transfer: { state: 'preparing', target: 'available' } }],
    ['a transfer is quiescing beside an unavailable runner', { runner: 'unavailable', transfer: { state: 'quiescing', target: 'unavailable' } }],
    ['a transfer is starting beside an unavailable runner', { runner: 'unavailable', transfer: { state: 'starting', target: 'unavailable' } }],
    // The server ends the hold of a browser only.
    ['the unavailable runner is not a browser', { runner: 'unavailable', notBrowser: 'runner' }],
    ['the unavailable target of an uncertain transfer is not a browser', { runner: 'available', transfer: { state: 'uncertain', target: 'unavailable' }, notBrowser: 'target' }],
  ] as [string, Held][])('is not offered while %s', async (_case, held) => {
    const { item } = await openMenu(held)
    expect(item()).not.toBeInTheDocument()
  })

  it.each([
    ['disconnected', { connected: false }],
    ['recovering local playback', { localRecovery: { status: 'recovering', message: 'Checking previous local playback…' } }],
  ] as [string, Partial<PlaybackConnection>][])('is disabled while the tab is %s', async (_case, connection) => {
    const { item } = await openMenu({ connection })
    expect(item()).toHaveAttribute('data-disabled')
  })

  it('never names this page as the device that does not answer', async () => {
    const client = new QueryClient()
    client.setQueryData(PLAYBACK_CONNECTION_KEY, { connected: true, error: null, endpoint: { destinationId: 'local', incarnationId: 'local-tab', epoch: 1 } })
    client.setQueryData(PLAYBACK_SESSION_KEY, {
      media: { kind: 'song', publicId: 'song' }, queue: ['song'], position: 7, observedState: 'playing', activeDestinationId: 'local', activeIncarnationId: 'local-tab', transfer: null,
      destinations: [{ destinationId: 'local', incarnationId: 'local-tab', name: 'Local browser', kind: 'browser', available: false, capabilities: ['song'] }],
    })
    render(<QueryClientProvider client={client}><PlaybackDestinationSelector /></QueryClientProvider>)
    const button = screen.getByRole('button', { name: 'Playback destination' })
    expect(button.title).not.toContain('does not answer')
    fireEvent.keyDown(button, { key: 'ArrowDown' })

    expect(await screen.findByRole('menu')).not.toHaveTextContent('does not answer')
    expect(screen.queryByRole('menuitem', { name: 'Play here anyway' })).not.toBeInTheDocument()
  })

  it('names the unavailable runner, the action and what happens to playback that is still going on', async () => {
    await openMenu({ runner: 'unavailable' })
    expect(screen.getByRole('status')).toHaveTextContent(`Firefox on Linux does not answer. It may still be playing. ${consequence}`)
  })

  it('speaks of the other device when the runner is no longer listed', async () => {
    await openMenu({ runner: 'missing' })
    expect(screen.getByRole('status')).toHaveTextContent(`The other device does not answer. It may still be playing. ${consequence}`)
  })

  it('says only that the runner has not confirmed its stop while a transfer keeps the action away', async () => {
    await openMenu({ runner: 'unavailable', transfer: { state: 'preparing', target: 'available' } })
    expect(screen.getByRole('status')).toHaveTextContent('Firefox on Linux does not answer. It may still be playing.')
    expect(screen.getByRole('status')).not.toHaveTextContent('Play here anyway')
  })

  it('adds the action and its consequence to the uncertain-transfer status when the target is unavailable, in one status line', async () => {
    const { item } = await openMenu({ runner: 'unavailable', transfer: { state: 'uncertain', target: 'unavailable' } })
    expect(screen.getAllByRole('status')).toHaveLength(1)
    expect(screen.getByRole('status')).toHaveTextContent(
      `The destination has not confirmed it stopped. Playback here remains paused until it is safe to resume. It is unavailable. ${consequence}`)
    expect(item()).toBeInTheDocument()
    expect(screen.getByRole('menuitem', { name: 'Check destination stopped' })).toBeInTheDocument()
  })

  it('leaves the uncertain-transfer status as it was when the target can still answer', async () => {
    await openMenu({ runner: 'available', transfer: { state: 'uncertain', target: 'available' } })
    expect(screen.getByRole('status').textContent).toBe('The destination has not confirmed it stopped. Playback here remains paused until it is safe to resume.')
    expect(screen.getByRole('menuitem', { name: 'Check destination stopped' })).toBeInTheDocument()
  })

  it('is a menu item the keyboard reaches, asks once, stays disabled while it asks and closes the menu once accepted', async () => {
    let accept!: () => void
    const { override, item } = await openMenu({}, vi.fn(() => new Promise<void>(resolve => { accept = resolve })))
    const action = item()!
    act(() => { action.focus() })
    expect(action).toHaveFocus()

    fireEvent.keyDown(action, { key: 'Enter' })

    await waitFor(() => expect(item()).toHaveAttribute('data-disabled'))
    expect(override).toHaveBeenCalledOnce()
    expect(screen.getByRole('menu')).toBeInTheDocument()
    fireEvent.keyDown(action, { key: 'Enter' })
    expect(override).toHaveBeenCalledOnce()

    await act(async () => { accept() })
    await waitFor(() => expect(screen.queryByRole('menu')).not.toBeInTheDocument())
  })

  it('keeps the menu open on a refusal, shows the server\'s reason where the listener pressed and leaves the action in place', async () => {
    const reason = 'The destination is still connected. Stop playback there.'
    const { override, item } = await openMenu({}, vi.fn(async () => { throw new Error(reason) }))

    fireEvent.click(item()!)

    expect(await screen.findByRole('alert')).toHaveTextContent(reason)
    expect(override).toHaveBeenCalledOnce()
    expect(screen.getByRole('menu')).toBeInTheDocument()
    expect(item()).toBeInTheDocument()
    expect(item()).not.toHaveAttribute('data-disabled')
  })
})
