import { beforeEach, describe, expect, it, vi } from 'vitest'
import { readSubtitlePreferences } from '../subtitle-preferences-api'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/shared/api-client/axios-instance', () => ({ AXIOS_INSTANCE: { get } }))

beforeEach(() => vi.clearAllMocks())

describe('on-demand subtitle preference reads', () => {
  it('reads again for a new source and passes cancellation through unchanged', async () => {
    const first = { version: 1, choice: null, effectiveTrackKey: 's3', source: 'source' }
    const next = { version: 2, choice: null, effectiveTrackKey: null, source: 'account' }
    get.mockResolvedValueOnce({ data: { data: first } }).mockResolvedValueOnce({ data: { data: next } })
    const abort = new AbortController()
    const source = { videoId: 'video-one', episodeId: 'episode-one' }

    expect(await readSubtitlePreferences(source, abort.signal)).toEqual(first)
    expect(await readSubtitlePreferences({ ...source, videoId: 'video-two' }, abort.signal)).toEqual(next)
    expect(get).toHaveBeenNthCalledWith(1, '/api/user/subtitle-preferences', { params: source, signal: abort.signal })
    expect(get).toHaveBeenCalledTimes(2)
  })
})
