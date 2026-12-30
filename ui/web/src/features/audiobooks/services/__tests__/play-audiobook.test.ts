import { expect, it, vi } from 'vitest'
import { playSpokenItem } from '@/features/player/services/spoken-controls'
import { playAudiobook } from '../play-audiobook'

vi.mock('@/features/player/services/spoken-controls', () => ({ playSpokenItem: vi.fn(async () => undefined) }))

it('leaves the place to the player, and gives the beginning of a chapter in seconds of the book', async () => {
  await playAudiobook('salt-road')
  await playAudiobook('salt-road', { fromMs: 90_500 })

  expect(vi.mocked(playSpokenItem).mock.calls).toEqual([['salt-road', undefined], ['salt-road', 90.5]])
})
