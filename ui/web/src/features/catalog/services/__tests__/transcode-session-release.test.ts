import { beforeEach, describe, expect, it, vi } from 'vitest'

const keepalive = vi.hoisted(() => ({
  tokenChanged: null as (() => void) | null,
  signed: 0,
}))
vi.mock('@/shared/api-client/keepalive-request', () => ({
  onAccessTokenChange: vi.fn((listener: () => void) => {
    keepalive.tokenChanged = listener
    return vi.fn()
  }),
  prepareKeepaliveRequest: vi.fn(async (method: 'DELETE', path: string) => ({
    method, url: `https://baander.app${path}`, headers: { DPoP: `proof-${++keepalive.signed}` },
  })),
  sendKeepaliveRequest: vi.fn(),
}))

import { prepareKeepaliveRequest, sendKeepaliveRequest } from '@/shared/api-client/keepalive-request'
import { RELEASE_RESIGN_MS, TranscodeSessionRelease } from '../transcode-session-release'

const settled = () => new Promise<void>(resolve => { setTimeout(resolve, 0) })

describe('the release of a stream when its page goes away', () => {
  let now = 0
  beforeEach(() => {
    now = 0
    keepalive.signed = 0
    vi.mocked(prepareKeepaliveRequest).mockClear()
    vi.mocked(sendKeepaliveRequest).mockClear()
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

    expect(sendKeepaliveRequest).not.toHaveBeenCalled()
  })
})
