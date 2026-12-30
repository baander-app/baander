import { afterEach, expect, it, vi } from 'vitest'
import { toast } from 'sonner'
import { playAudiobook, provideAudiobookPlayer } from '../play-audiobook'

vi.mock('sonner', () => ({ toast: { error: vi.fn() } }))

const removals: (() => void)[] = []
afterEach(() => {
  removals.splice(0).forEach(remove => remove())
  vi.clearAllMocks()
})

function aPlayer(play = vi.fn(async () => undefined)) {
  removals.push(provideAudiobookPlayer(play))
  return play
}

it('leaves the place to the player, and gives the beginning of a chapter in seconds of the book', async () => {
  const play = aPlayer()

  await playAudiobook('salt-road')
  await playAudiobook('salt-road', { fromMs: 90_500 })

  expect(play.mock.calls).toEqual([['salt-road', undefined], ['salt-road', 90.5]])
})

it('says why a book could not be played', async () => {
  aPlayer(vi.fn(async () => { throw new Error('The playback connection is unavailable.') }))

  await playAudiobook('salt-road')

  expect(toast.error).toHaveBeenCalledWith('The audiobook could not be played.', {
    description: 'The playback connection is unavailable.',
  })
})
