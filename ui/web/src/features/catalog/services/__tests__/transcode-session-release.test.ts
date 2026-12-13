import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const keepalive = vi.hoisted(() => ({
  tokenChanged: null as (() => void) | null,
  departures: new Set<() => void>(),
  signed: 0,
}))
vi.mock('@/shared/api-client/keepalive-request', () => ({
  onAccessTokenChange: vi.fn((listener: () => void) => {
    keepalive.tokenChanged = listener
    return vi.fn()
  }),
  onPageDeparture: vi.fn((depart: () => void) => {
    keepalive.departures.add(depart)
    return () => {
      keepalive.departures.delete(depart)
    }
  }),
  prepareKeepaliveRequest: vi.fn(async (method: 'DELETE', path: string) => ({
    method, url: `https://baander.app${path}`, headers: { DPoP: `proof-${++keepalive.signed}` },
  })),
  sendKeepaliveRequest: vi.fn(),
}))

import { prepareKeepaliveRequest, sendKeepaliveRequest } from '@/shared/api-client/keepalive-request'
import { advanceAuthorization, synchronizeOwnership } from '@/shared/live/ownership'
import { RELEASE_RESIGN_MS, TranscodeSessionRelease } from '../transcode-session-release'

const settled = () => new Promise<void>(resolve => { setTimeout(resolve, 0) })
const depart = () => {
  for (const leave of keepalive.departures) leave()
}
const sentUrls = () => vi.mocked(sendKeepaliveRequest).mock.calls.map(([request]) => request.url)

describe('the release of a stream when its page goes away', () => {
  let now = 0
  beforeEach(() => {
    now = 0
    keepalive.signed = 0
    vi.mocked(prepareKeepaliveRequest).mockClear()
    vi.mocked(sendKeepaliveRequest).mockClear()
  })
  afterEach(() => {
    // A kept release outlives its test unless the page goes away.
    depart()
    keepalive.departures.clear()
    synchronizeOwnership(null)
    vi.useRealTimers()
  })

  it('signs the cancellation of the tracked session and sends it once when the page goes away', async () => {
    const release = new TranscodeSessionRelease(() => now)
    release.track('session 1')
    await settled()

    expect(prepareKeepaliveRequest).toHaveBeenCalledExactlyOnceWith('DELETE', '/api/transcode/sessions/session%201')
    release.send()
    release.send()
    expect(sendKeepaliveRequest).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ headers: { DPoP: 'proof-1' } }))
  })

  it('signs again once the proof has aged, when the session changes and when the access token is replaced', async () => {
    const release = new TranscodeSessionRelease(() => now)
    release.track('session-1')
    await settled()
    now += RELEASE_RESIGN_MS - 1
    release.track('session-1')
    await settled()
    expect(prepareKeepaliveRequest).toHaveBeenCalledTimes(1)

    now += 1
    release.track('session-1')
    await settled()
    expect(prepareKeepaliveRequest).toHaveBeenCalledTimes(2)

    keepalive.tokenChanged?.()
    await settled()
    expect(prepareKeepaliveRequest).toHaveBeenCalledTimes(3)

    release.track('session-2')
    await settled()
    expect(prepareKeepaliveRequest).toHaveBeenLastCalledWith('DELETE', '/api/transcode/sessions/session-2')
    release.send()
    expect(sendKeepaliveRequest).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ url: 'https://baander.app/api/transcode/sessions/session-2' }))
  })

  it('sends nothing for a session it no longer tracks, before its proof is signed, or once disposed', async () => {
    const release = new TranscodeSessionRelease(() => now)
    release.track('session-1')
    release.send()
    await settled()
    release.track(null)
    release.send()
    release.track('session-2')
    await settled()
    release.dispose()
    release.send()
    depart()

    expect(sendKeepaliveRequest).not.toHaveBeenCalled()
  })

  it('sends itself when the page goes away', async () => {
    const release = new TranscodeSessionRelease(() => now)
    release.track('session-1')
    await settled()

    depart()

    expect(sentUrls()).toEqual(['https://baander.app/api/transcode/sessions/session-1'])
  })

  it('keeps the cancellation of a stopped player signed until the page goes away', async () => {
    vi.useFakeTimers()
    const release = new TranscodeSessionRelease()
    release.track('session-1')
    await vi.advanceTimersByTimeAsync(0)

    release.keep()
    await vi.advanceTimersByTimeAsync(RELEASE_RESIGN_MS * 3)
    expect(prepareKeepaliveRequest).toHaveBeenCalledTimes(4)
    keepalive.tokenChanged?.()
    await vi.advanceTimersByTimeAsync(0)
    expect(prepareKeepaliveRequest).toHaveBeenCalledTimes(5)

    depart()
    depart()
    expect(sendKeepaliveRequest).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ headers: { DPoP: 'proof-5' } }))

    // Sent, it has nothing left to do and signs nothing more.
    await vi.advanceTimersByTimeAsync(RELEASE_RESIGN_MS * 3)
    expect(prepareKeepaliveRequest).toHaveBeenCalledTimes(5)
  })

  it('gives a kept cancellation up once a player of the page tracks a stream', async () => {
    vi.useFakeTimers()
    const stopped = new TranscodeSessionRelease()
    stopped.track('session-1')
    await vi.advanceTimersByTimeAsync(0)
    stopped.keep()
    const next = new TranscodeSessionRelease()
    next.track(null)
    await vi.advanceTimersByTimeAsync(0)
    depart()
    expect(sentUrls()).toEqual(['https://baander.app/api/transcode/sessions/session-1'])

    const kept = new TranscodeSessionRelease()
    kept.track('session-2')
    await vi.advanceTimersByTimeAsync(0)
    kept.keep()
    const playing = new TranscodeSessionRelease()
    playing.track('session-3')
    await vi.advanceTimersByTimeAsync(RELEASE_RESIGN_MS)
    const signed = vi.mocked(prepareKeepaliveRequest).mock.calls.length
    await vi.advanceTimersByTimeAsync(RELEASE_RESIGN_MS * 3)
    expect(vi.mocked(prepareKeepaliveRequest).mock.calls.length).toBe(signed)

    depart()
    expect(sentUrls()).toEqual([
      'https://baander.app/api/transcode/sessions/session-1',
      'https://baander.app/api/transcode/sessions/session-3',
    ])
  })

  it('gives a kept cancellation up when another account takes the page over, not when the same one renews its authorization', async () => {
    vi.useFakeTimers()
    synchronizeOwnership('member-a')
    const renewed = new TranscodeSessionRelease()
    renewed.track('session-1')
    await vi.advanceTimersByTimeAsync(0)
    renewed.keep()

    advanceAuthorization()
    depart()
    expect(sentUrls()).toEqual(['https://baander.app/api/transcode/sessions/session-1'])

    const replaced = new TranscodeSessionRelease()
    replaced.track('session-2')
    await vi.advanceTimersByTimeAsync(0)
    replaced.keep()
    const signed = vi.mocked(prepareKeepaliveRequest).mock.calls.length

    // The other account could not end the stream anyway: the session is not its own.
    synchronizeOwnership('member-b')
    await vi.advanceTimersByTimeAsync(RELEASE_RESIGN_MS * 2)
    depart()
    expect(sentUrls()).toEqual(['https://baander.app/api/transcode/sessions/session-1'])
    expect(prepareKeepaliveRequest).toHaveBeenCalledTimes(signed)
  })

  it('keeps nothing once it was sent, as when the page goes into the back/forward cache', async () => {
    vi.useFakeTimers()
    const release = new TranscodeSessionRelease()
    release.track('session-1')
    await vi.advanceTimersByTimeAsync(0)

    depart()
    release.keep()
    await vi.advanceTimersByTimeAsync(RELEASE_RESIGN_MS * 2)
    depart()

    expect(sendKeepaliveRequest).toHaveBeenCalledOnce()
    expect(prepareKeepaliveRequest).toHaveBeenCalledOnce()
  })

  it('keeps nothing for a player that held no session', async () => {
    vi.useFakeTimers()
    const release = new TranscodeSessionRelease()
    release.track(null)
    release.keep()
    await vi.advanceTimersByTimeAsync(RELEASE_RESIGN_MS * 2)

    depart()

    expect(prepareKeepaliveRequest).not.toHaveBeenCalled()
    expect(sendKeepaliveRequest).not.toHaveBeenCalled()
    expect(keepalive.departures.size).toBe(0)
  })
})
