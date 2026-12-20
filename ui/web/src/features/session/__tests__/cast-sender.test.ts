import MockAdapter from 'axios-mock-adapter'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import {
  CAST_NAMESPACE,
  castPlaybackMedia,
  resetCastSenderForTests,
  sendCastCommand,
  stopCast,
  supportsCastSender,
} from '../services/cast-sender'
import { useCastSenderStore } from '../stores/cast-sender-store'

interface FakeSession {
  sendMessage: ReturnType<typeof vi.fn>
  addMessageListener: ReturnType<typeof vi.fn>
  addUpdateListener: ReturnType<typeof vi.fn>
  endSession: ReturnType<typeof vi.fn>
  getCastDevice: () => { friendlyName: string }
}

function installFramework() {
  const session: FakeSession = {
    sendMessage: vi.fn(),
    addMessageListener: vi.fn(),
    addUpdateListener: vi.fn(),
    endSession: vi.fn(),
    getCastDevice: () => ({ friendlyName: 'Living Room TV' }),
  }
  const context = {
    setOptions: vi.fn(),
    requestSession: vi.fn(async () => session),
    getCurrentSession: vi.fn(() => session),
    endCurrentSession: vi.fn(),
  }
  ;(window as unknown as { cast: unknown }).cast = {
    framework: { CastContext: { getInstance: () => context } },
  }
  return { context, session }
}

describe('Cast Web Sender', () => {
  let mock: MockAdapter

  beforeEach(() => {
    vi.stubEnv('VITE_CAST_RECEIVER_APP_ID', 'APP123')
    mock = new MockAdapter(AXIOS_INSTANCE, { onNoMatch: 'throwException' })
  })

  afterEach(() => {
    resetCastSenderForTests()
    mock.restore()
    vi.unstubAllEnvs()
    Reflect.deleteProperty(window, 'cast')
  })

  it('issues a receiver grant and loads it into the configured custom receiver', async () => {
    const { context, session } = installFramework()
    mock.onPost('/api/receiver-grants').reply(200, {
      data: {
        id: 'grant-1',
        token: 't'.repeat(64),
        renewalToken: 'r'.repeat(64),
        url: '/api/receiver/track?token=' + 't'.repeat(64),
        mediaKind: 'song',
        mediaPublicId: 'songPublicId000000001',
        destinationId: 'destPublicId00000001',
        delivery: { kind: 'original' },
        expiresAt: '2026-12-20T15:00:00+00:00',
      },
    })

    expect(supportsCastSender()).toBe(true)
    await castPlaybackMedia({
      destinationId: 'destPublicId00000001',
      mediaKind: 'song',
      mediaPublicId: 'songPublicId000000001',
      position: 12,
      paused: false,
    })

    expect(mock.history.post).toHaveLength(1)
    expect(JSON.parse(mock.history.post[0].data)).toMatchObject({
      destinationId: 'destPublicId00000001',
      mediaKind: 'song',
      mediaPublicId: 'songPublicId000000001',
      delivery: 'original',
    })
    expect(context.setOptions).toHaveBeenCalledWith(expect.objectContaining({ receiverApplicationId: 'APP123' }))
    expect(session.sendMessage).toHaveBeenCalledWith(
      CAST_NAMESPACE,
      expect.stringContaining('"type":"load"'),
      undefined,
      expect.any(Function),
    )
    const load = JSON.parse(session.sendMessage.mock.calls[0][1])
    expect(load).toMatchObject({
      grantId: 'grant-1',
      renewalToken: 'r'.repeat(64),
      url: expect.stringContaining('/api/receiver/track?token='),
      position: 12,
      paused: false,
    })
    expect(load.renewalUrl).toContain('/api/receiver-grants/grant-1/renew-with-token')
    expect(useCastSenderStore.getState()).toMatchObject({
      connected: true,
      receiverName: 'Living Room TV',
      error: null,
    })

    expect(sendCastCommand({ type: 'pause' })).toBe(true)
    expect(session.sendMessage).toHaveBeenLastCalledWith(CAST_NAMESPACE, '{"type":"pause"}')
    expect(sendCastCommand({ type: 'seek', position: 42 })).toBe(true)
    expect(session.sendMessage).toHaveBeenLastCalledWith(CAST_NAMESPACE, '{"type":"seek","position":42}')
    stopCast()
    expect(session.endSession).toHaveBeenCalledWith(true)
    expect(useCastSenderStore.getState().connected).toBe(false)
  })

  it('is unavailable without a configured receiver application id', () => {
    vi.stubEnv('VITE_CAST_RECEIVER_APP_ID', '')
    expect(supportsCastSender()).toBe(false)
  })
})
