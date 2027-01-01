import { render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it } from 'vitest'
import { usePlayerStore, type Track } from '@/features/player/stores/player-store'
import { QueueTab } from '../QueueTab'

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

describe('QueueTab', () => {
  afterEach(() => usePlayerStore.setState(initialState, true))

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

  it('says that a song is unavailable in front of its artist, and does not play it', () => {
    showQueue([song('one'), song('two', { available: false })], 0)

    const title = screen.getByText('Song two').closest('button')

    expect(title).toBeDisabled()
    expect(title).toHaveTextContent('Unavailable · Ghita Nørby')
  })
})
