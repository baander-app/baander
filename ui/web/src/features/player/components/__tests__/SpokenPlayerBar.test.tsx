import { act, cleanup, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { spokenItem } from '@/features/session/__tests__/spoken-item-fixture'
import { registerPlaybackIntentHandler, type PlaybackIntent } from '@/features/session/services/playback-execution'
import type { SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import '@/shared/i18n'
import type { ListeningPositions, ListeningState } from '../../services/listening-positions'
import { provideListeningPositions } from '../../services/spoken-controls'
import { NowPlayingBar } from '../NowPlayingBar'
import { usePlayerStore } from '../../stores/player-store'
import { spokenTime } from '../../stores/player-time-tracker'
import { useSpokenStore } from '../../stores/spoken-store'

vi.mock('@/features/session/components/PlaybackDestinationSelector', () => ({ PlaybackDestinationSelector: () => null }))
vi.mock('@/features/party/components/PartyInviteButton', () => ({ PartyInviteButton: () => <span data-testid="party-invite" /> }))

// jsdom lays nothing out, so the virtualizer would render no rows; this one renders them all.
vi.mock('@tanstack/react-virtual', () => ({
  useVirtualizer: ({ count }: { count: number }) => ({
    getTotalSize: () => count * 44,
    getVirtualItems: () => Array.from({ length: count }, (_, index) => ({ index, start: index * 44 })),
    scrollToIndex: () => undefined,
  }),
}))

const HOUR = 3600
const book = spokenItem([20 * HOUR], [
  { title: 'The harbour', start: 0, end: 2 * HOUR },
  { title: null, start: 2 * HOUR, end: 5 * HOUR },
  { title: 'Low tide', start: 5 * HOUR, end: 20 * HOUR },
])
const song = { publicId: 'five', title: 'The fifth song', available: true }

let intents: PlaybackIntent[]
let unregister: () => void
let isPhone: boolean

function show(item: SpokenItemResource, time: number) {
  useSpokenStore.getState().show(item)
  useSpokenStore.getState().observe({ isPlaying: true, heardAt: Date.now() })
  spokenTime.update(time)
  render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter><NowPlayingBar /></MemoryRouter>
    </QueryClientProvider>,
  )

  return userEvent.setup()
}

const display = () => within(screen.getByRole('group', { name: 'Now playing' }))
const button = (name: string | RegExp) => screen.getByRole('button', { name })

beforeEach(() => {
  intents = []
  isPhone = false
  unregister = registerPlaybackIntentHandler(async (intent) => { intents.push(intent) })
  vi.stubGlobal('matchMedia', () => ({ matches: isPhone, addEventListener: () => undefined, removeEventListener: () => undefined }))
  usePlayerStore.setState({ queue: [song], currentIndex: 0, currentTrack: song, leftSong: null })
})

afterEach(() => {
  cleanup()
  unregister()
  vi.unstubAllGlobals()
  useSpokenStore.setState(useSpokenStore.getInitialState(), true)
  usePlayerStore.setState(usePlayerStore.getInitialState(), true)
})

describe('the player bar for a book', () => {
  it('spans the chapter with its slider, and tells the time in the whole book in hours', () => {
    show(book, 2 * HOUR + 65)

    expect(display().getByText('The Lighthouse Keeper')).toBeInTheDocument()
    expect(display().getByText('Chapter 2 · Ellen Winther')).toBeInTheDocument()
    expect(display().getByText('1:05')).toBeInTheDocument()
    expect(display().getByText('3:00:00')).toBeInTheDocument()
    expect(display().getByText('2:01:05 / 20:00:00')).toBeInTheDocument()
    const slider = display().getByRole('slider', { name: 'Seek in the chapter' })
    expect(slider).toHaveAttribute('aria-valuemax', String(3 * HOUR))
    expect(slider).toHaveAttribute('aria-valuetext', '1:05 of 3:00:00')
  })

  it('seeks to a time in the book from the slider of the chapter', async () => {
    const user = show(book, 2 * HOUR + 65)
    act(() => display().getByRole('slider').focus())
    await user.keyboard('{ArrowRight}')

    expect(intents).toEqual([{ action: 'seek', position: 2 * HOUR + 66 }])
  })

  it('spans the whole episode without chapters, and has no list of them', () => {
    show(spokenItem([4330]), 3725)

    expect(display().getByText('1:02:05')).toBeInTheDocument()
    expect(display().getByText('1:12:10')).toBeInTheDocument()
    expect(display().getByRole('slider', { name: 'Seek' })).toHaveAttribute('aria-valuemax', '4330')
    expect(screen.queryByRole('button', { name: 'Chapters' })).toBeNull()
    expect(button('Next chapter')).toBeDisabled()
  })

  it('has chapters and skips in place of songs, shuffle and repeat, and no party', async () => {
    const user = show(book, 2 * HOUR + 65)
    const transport = within(screen.getByRole('group', { name: 'Playback controls' }))
    expect(transport.getAllByRole('button').map(control => control.getAttribute('aria-label'))).toEqual([
      'Previous chapter', 'Back 15 seconds', 'Pause', 'Forward 30 seconds', 'Next chapter',
    ])
    expect(screen.queryByTestId('party-invite')).toBeNull()

    await user.click(button('Forward 30 seconds'))
    await user.click(button('Back 15 seconds'))
    await user.click(button('Next chapter'))
    await user.click(button('Previous chapter'))
    await user.click(button('Pause'))
    expect(intents).toEqual([
      { action: 'seek', position: 2 * HOUR + 95 },
      { action: 'seek', position: 2 * HOUR + 50 },
      { action: 'seek', position: 5 * HOUR },
      { action: 'seek', position: 2 * HOUR },
      { action: 'pause' },
    ])
  })

  it('leads back to the music while a queue is kept', async () => {
    const user = show(book, 100)
    await user.click(button('Back to music'))

    expect(intents).toEqual([expect.objectContaining({ action: 'load', media: { kind: 'song', publicId: 'five' }, desiredState: 'paused' })])
  })

  it('leads nowhere without music', () => {
    usePlayerStore.setState({ queue: [], currentIndex: -1, currentTrack: null })
    show(book, 100)

    expect(screen.queryByRole('button', { name: 'Back to music' })).toBeNull()
  })

  it('offers Pause while it asks where to go on, and stays paused after a press', async () => {
    const user = show(book, 100)
    act(() => useSpokenStore.getState().observe({ isPlaying: false, heardAt: Date.now() - 2 * HOUR * 1000 }))
    let answer = () => undefined as void
    const state = vi.fn(() => new Promise<ListeningState>((resolve) => {
      answer = () => resolve({ position: null, finishedAt: null, speed: null, updatedAt: null })
    }))
    const forget = provideListeningPositions({ state } as unknown as ListeningPositions)
    await user.click(button('Play'))
    expect(button('Pause')).toHaveAttribute('aria-busy', 'true')

    await user.click(button('Pause'))
    await act(async () => answer())
    expect(button('Play')).toHaveAttribute('aria-busy', 'false')
    expect(intents).toEqual([])
    forget()
  })

  it.each([
    ['preparing', 'Preparing…'],
    ['reconnecting', 'Reconnecting…'],
  ] as const)('says that it is %s in place of the time', (status, text) => {
    show(book, 100)
    act(() => useSpokenStore.getState().observe({ status }))

    expect(display().getByText(text)).toBeInTheDocument()
    expect(screen.getByRole('status')).toHaveTextContent(text)
  })
})

describe('the tools of the player bar for a book', () => {
  it('change the speed by a step, a favourite and the slider', async () => {
    const user = show(book, 100)
    await user.click(button('Speed: 1×'))
    await user.click(button('Faster'))
    await user.click(button('1.5×'))
    act(() => screen.getByRole('slider', { name: 'Speed' }).focus())
    await user.keyboard('{End}')

    expect(intents.map(intent => 'rate' in intent && intent.rate)).toEqual([1.05, 1.5, 3])
  })

  it('go to a chapter from the list, with the arrow keys as well', async () => {
    const user = show(book, 2 * HOUR + 65)
    await user.click(button('Chapters'))
    expect(button('Chapter 2, 2:00:00')).toHaveAttribute('aria-current', 'true')

    act(() => button('Chapter 2, 2:00:00').focus())
    await user.keyboard('{ArrowDown}')
    await vi.waitFor(() => expect(button('Low tide, 5:00:00')).toHaveFocus())
    await user.keyboard('{Enter}')
    expect(intents).toEqual([{ action: 'seek', position: 5 * HOUR }])
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('set the sleep timer, whose button then tells what is left', async () => {
    const user = show(book, 100)
    await user.click(button('Sleep timer'))
    await user.click(button('30 minutes'))
    await user.click(button('Sleep timer: 30 minutes left'))
    expect(button('30 minutes')).toHaveAttribute('aria-pressed', 'true')

    await user.click(button('End of chapter'))
    expect(useSpokenStore.getState().sleep).toMatchObject({ choice: 'chapter', endsAt: null })
    expect(button('Sleep timer: end of chapter')).toBeInTheDocument()
  })

  it('stand behind one button on a phone', async () => {
    isPhone = true
    const user = show(book, 100)
    expect(screen.queryByRole('button', { name: 'Speed: 1×' })).toBeNull()

    await user.click(button('More'))
    expect(screen.getAllByRole('menuitem').map(item => item.textContent)).toEqual([
      'Speed: 1×', 'Chapters', 'Sleep timer', 'Back to music', 'Equalizer',
    ])
    await user.click(screen.getByRole('menuitem', { name: 'Sleep timer' }))
    await user.click(within(screen.getByRole('dialog', { name: 'Sleep timer' })).getByRole('button', { name: '15 minutes' }))
    expect(useSpokenStore.getState().sleep?.choice).toBe(15)
    expect(screen.queryByRole('dialog')).toBeNull()
  })
})
