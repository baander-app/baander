import { act, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { usePlayerStore, type Track } from '@/features/player/stores/player-store'
import { QueueTab } from '../QueueTab'

const ROW_PX = 48
const initialState = usePlayerStore.getState()

function song(publicId: string, overrides: Partial<Track> = {}): Track {
  return {
    publicId,
    title: `Song ${publicId}`,
    artistName: 'Ghita Nørby',
    duration: 235,
    available: true,
    ...overrides,
  }
}

function showQueue(queue: Track[], currentIndex: number) {
  usePlayerStore.setState({
    queue,
    currentIndex,
    currentTrack: queue[currentIndex] ?? null,
  })
  render(<QueueTab />)
}

/** Gives each row a place in a column, so the keyboard sensor can find its neighbours. */
function layOutRows() {
  vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
    const rows = [...document.querySelectorAll('button[aria-label^="Remove"], [aria-label="Playing"]')]
    const index = rows.findIndex((row) => this.contains(row))
    const holdsOneRow = rows.filter((row) => this.contains(row)).length === 1

    return holdsOneRow
      ? new DOMRect(0, index * ROW_PX, 320, ROW_PX)
      : new DOMRect(0, 0, 320, 600)
  })
}

async function press(handle: HTMLElement, key: string, code = key) {
  fireEvent.keyDown(handle, { key, code })
  await act(() => new Promise((resolve) => setTimeout(resolve, 20)))
}

describe('QueueTab', () => {
  afterEach(() => {
    vi.restoreAllMocks()
    usePlayerStore.setState(initialState, true)
  })

  it('names the song that each handle moves, and gives the playing song none', () => {
    showQueue([song('one'), song('two')], 0)

    expect(screen.getByRole('button', { name: 'Move Song two' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Move Song one' })).not.toBeInTheDocument()
  })

  it('marks only the place that plays when a song is in the queue twice', () => {
    showQueue([song('one'), song('two'), song('one')], 0)

    expect(screen.getAllByRole('img', { name: 'Playing' })).toHaveLength(1)
    expect(screen.getAllByRole('button', { name: 'Remove Song one' })).toHaveLength(1)
  })

  it('plays the copy that was clicked', () => {
    const playQueueIndex = vi.fn()
    usePlayerStore.setState({ playQueueIndex })
    showQueue([song('one'), song('two'), song('one')], 0)

    fireEvent.click(screen.getAllByText('Song one')[1])

    expect(playQueueIndex).toHaveBeenCalledExactlyOnceWith(2)
  })

  it('moves the copy whose handle was used', async () => {
    const reorderQueue = vi.fn()
    usePlayerStore.setState({ reorderQueue })
    layOutRows()
    showQueue([song('two'), song('one'), song('one'), song('three')], 0)

    const handle = screen.getAllByRole('button', { name: 'Move Song one' })[1]
    handle.focus()
    await press(handle, ' ', 'Space')
    await press(handle, 'ArrowDown')
    await press(handle, ' ', 'Space')

    expect(reorderQueue).toHaveBeenCalledExactlyOnceWith(2, 3)
  })

  it('says that a song is unavailable in front of its artist, and does not play it', () => {
    showQueue([song('one'), song('two', { available: false })], 0)

    const title = screen.getByText('Song two').closest('button')

    expect(title).toBeDisabled()
    expect(title).toHaveTextContent('Unavailable · Ghita Nørby')
  })
})
