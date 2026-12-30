import { expect, it, vi } from 'vitest'
import { playSpokenItem } from '@/features/player/services/spoken-controls'
import { playEpisode } from '../play-episode'

vi.mock('@/features/player/services/spoken-controls', () => ({ playSpokenItem: vi.fn(async () => undefined) }))

it('names an episode as one, and gives the beginning of a chapter in seconds', async () => {
  await playEpisode('old-pier')
  await playEpisode('old-pier', { fromMs: 90_500 })

  expect(vi.mocked(playSpokenItem).mock.calls).toEqual([['old-pier', undefined, 'episode'], ['old-pier', 90.5, 'episode']])
})
