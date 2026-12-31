import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { registerPlaybackIntentHandler, type PlaybackIntent } from '@/features/session/services/playback-execution'
import { Toaster } from '@/shared/components/ui/sonner'
import { useKeyboardShortcuts } from '@/shared/hooks/use-keyboard-shortcuts'
import { noticesGone } from '../../../../../tests/notices'
import { usePlayerStore, type Track } from '../../stores/player-store'
import { useClearedQueueOffer } from '../use-cleared-queue-offer'

const tracks: Track[] = [
  { publicId: 'first', title: 'First', available: true },
  { publicId: 'second', title: 'Second', available: true },
]

function Page() {
  useKeyboardShortcuts()
  useClearedQueueOffer()
  return <><input aria-label="Search" /><Toaster /></>
}

describe('clearing the queue', () => {
  let intents: string[]
  let unregister: () => void
  const observeQueue = (queue: Track[]) => usePlayerStore.getState().runtimeActions.observePlaybackState({ queue, currentTrack: queue[0] ?? null })
  const press = async (key: string, modifiers: object = {}, target: Element = document.body) => {
    await act(async () => { fireEvent.keyDown(target, { key, ...modifiers }) })
  }

  beforeEach(() => {
    intents = []
    unregister = registerPlaybackIntentHandler(async (intent: PlaybackIntent) => {
      if (intent.action !== 'queue' || !('operation' in intent)) return
      intents.push(intent.operation.type)
      observeQueue(intent.operation.type === 'restore' ? tracks : [])
    })
    usePlayerStore.setState({ queue: tracks, currentIndex: 0, currentTrack: tracks[0], isPlaying: true, clearedQueue: null })
    render(<MemoryRouter><Page /></MemoryRouter>)
  })

  afterEach(async () => {
    await noticesGone()
    cleanup()
    unregister()
  })

  it('takes a key combination, and never a single key or one typed in a field', async () => {
    await press('c')
    await press('Backspace', { ctrlKey: true, shiftKey: true })
    await press('Backspace', { ctrlKey: true, repeat: true })
    screen.getByLabelText('Search').focus()
    await press('Backspace', { ctrlKey: true }, screen.getByLabelText('Search'))
    expect(intents).toEqual([])
    screen.getByLabelText('Search').blur()
    await press('Backspace', { ctrlKey: true })
    await press('Backspace', { metaKey: true })
    expect(intents).toEqual(['clear', 'clear'])
  })

  it('offers to undo it until the queue is back', async () => {
    await act(async () => { usePlayerStore.getState().clearQueue() })
    expect(await screen.findByText('Queue cleared')).toBeInTheDocument()
    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Undo' })) })
    expect(intents).toEqual(['clear', 'restore'])
    expect(usePlayerStore.getState().queue).toEqual(tracks)
    await waitFor(() => expect(screen.queryByText('Queue cleared')).not.toBeInTheDocument())
  })

  it('takes the offer back when another queue plays', async () => {
    await act(async () => { usePlayerStore.getState().clearQueue() })
    expect(await screen.findByText('Queue cleared')).toBeInTheDocument()
    await act(async () => { observeQueue([tracks[1]]) })
    await waitFor(() => expect(screen.queryByText('Queue cleared')).not.toBeInTheDocument())
    await press('z', { ctrlKey: true })
    expect(intents).toEqual(['clear'])
  })

  it('says it once, also when the page comes back later', async () => {
    await act(async () => { usePlayerStore.getState().clearQueue() })
    expect(await screen.findByText('Queue cleared')).toBeInTheDocument()
    cleanup()
    render(<MemoryRouter><Page /></MemoryRouter>)
    await press('Shift')
    expect(screen.queryByText('Queue cleared')).not.toBeInTheDocument()
    await press('z', { ctrlKey: true })
    expect(intents).toEqual(['clear', 'restore'])
  })

  it('undoes it from the keyboard, once', async () => {
    await press('z', { ctrlKey: true })
    await press('Backspace', { ctrlKey: true })
    await press('z', { ctrlKey: true })
    await press('z', { ctrlKey: true })
    expect(intents).toEqual(['clear', 'restore'])
  })
})
