import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { PartySessionResource } from '@/shared/api-client/gen/endpoints'
import type { LiveTransportListener, SharedLiveTransport } from '@/shared/live/transport'
import { synchronizeOwnership } from '@/shared/live/ownership'
import { PartySocket } from '../services/party-socket'
import { usePartyStore } from '../stores/party-store'
import { OTHER_PARTY_ID, PARTY_ID, partyState } from './party-fixtures'

const api = vi.hoisted(() => ({
  index: vi.fn(),
  show: vi.fn(),
}))

vi.mock('@/shared/api-client/gen/endpoints', () => ({
  getPartySessionIndex: api.index,
  getPartySessionShow: api.show,
}))
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))

/** The server clock runs this far ahead of the browser's. */
const SERVER_AHEAD_MS = 4_000

/** What the server holds: the parties the account takes part in, and the full state of each. */
const server = {
  parties: [] as PartySessionResource[],
}

function serverInstant(localInstant: number, aheadMs = SERVER_AHEAD_MS): string {
  return new Date(localInstant + aheadMs).toISOString()
}

function harness() {
  let listener: LiveTransportListener = {}
  let connected = false
  const release = vi.fn()
  const transport = {
    subscribe: vi.fn((value: LiveTransportListener) => {
      listener = value
      return vi.fn()
    }),
    retain: vi.fn(() => release),
    isConnected: () => connected,
    send: vi.fn(),
  }
  const socket = new PartySocket({
    transport: transport as unknown as SharedLiveTransport,
    clock: { now: () => Date.now() },
  })
  const stop = socket.start()
  const messages = () => transport.send.mock.calls.map(([message]) => message as Record<string, unknown>)

  return {
    socket,
    stop,
    release,
    open: async () => {
      connected = true
      listener.onOpen?.()
      await vi.advanceTimersByTimeAsync(0)
    },
    close: () => {
      connected = false
      listener.onClose?.()
    },
    receive: async (message: object) => {
      listener.onMessage?.(message)
      await vi.advanceTimersByTimeAsync(0)
    },
    sent: (type: string) => messages().filter(message => message.type === type),
  }
}

function store() {
  return usePartyStore.getState()
}

beforeEach(() => {
  vi.useFakeTimers()
  vi.setSystemTime(new Date('2026-12-12T20:00:00.000Z'))
  synchronizeOwnership('principal-anna')
  usePartyStore.getState().reset()
  server.parties = [partyState({ revision: 3 })]
  // A listing leaves out the members and the queue.
  api.index.mockImplementation(async () => ({
    data: server.parties.map(party => ({
      ...party,
      members: undefined,
      queue: undefined,
    })),
  }))
  api.show.mockImplementation(async (publicId: string) => ({
    data: server.parties.find(party => party.publicId === publicId),
  }))
})

afterEach(() => {
  synchronizeOwnership(null)
  vi.clearAllMocks()
  vi.useRealTimers()
})

describe('party socket', () => {
  it('reads the account\'s party over HTTP when the socket opens and enters its room without claiming the device', async () => {
    const party = harness()

    await party.open()

    expect(store()).toMatchObject({
      sessionId: PARTY_ID,
      connected: true,
      party: { revision: 3 },
    })
    expect(party.sent('party.join')).toEqual([{
      type: 'party.join',
      sessionId: PARTY_ID,
    }])
    party.stop()
  })

  it('reloads the party over HTTP after a reconnect, keeping the last state while it is closed', async () => {
    const party = harness()
    await party.open()

    party.close()
    expect(store()).toMatchObject({
      connected: false,
      party: { revision: 3 },
    })
    server.parties = [partyState({
      revision: 7,
      playbackState: 'paused',
    })]
    await party.open()

    expect(api.show).toHaveBeenCalledTimes(2)
    expect(store().party).toMatchObject({
      revision: 7,
      playbackState: 'paused',
    })
    expect(party.sent('party.join')).toHaveLength(2)
    party.stop()
  })

  it('drops a pushed state older than the one it holds', async () => {
    server.parties = [partyState({ revision: 5 })]
    const party = harness()
    await party.open()

    await party.receive({
      type: 'party.state',
      sessionId: PARTY_ID,
      party: partyState({
        revision: 4,
        playbackState: 'paused',
      }),
    })
    expect(store().party).toMatchObject({
      revision: 5,
      playbackState: 'playing',
    })

    await party.receive({
      type: 'party.state',
      sessionId: PARTY_ID,
      party: partyState({ revision: 6, anchorPosition: 300 }),
    })
    expect(store().party).toMatchObject({
      revision: 6,
      anchorPosition: 300,
    })
    party.stop()
  })

  it('forgets the party when a reconnect finds the account no longer takes part in it', async () => {
    const party = harness()
    await party.open()

    party.close()
    server.parties = []
    await party.open()

    expect(store().sessionId).toBeNull()
    expect(store().party).toBeNull()
    party.stop()
  })

  it('reads the party again after a failed read while the socket stays open', async () => {
    api.index.mockRejectedValueOnce(new Error('Service unavailable'))
    const party = harness()

    await party.open()
    expect(store().party).toBeNull()

    await vi.advanceTimersByTimeAsync(2_000)
    expect(store().party?.revision).toBe(3)
    party.stop()
  })

  it('follows a party it is told about, reading it and entering its room', async () => {
    server.parties = []
    const party = harness()
    await party.open()

    server.parties = [partyState({ revision: 1 })]
    party.socket.follow(PARTY_ID)
    await vi.advanceTimersByTimeAsync(0)

    expect(store().party?.revision).toBe(1)
    expect(party.sent('party.join')).toEqual([{
      type: 'party.join',
      sessionId: PARTY_ID,
    }])
    party.stop()
  })

  it('estimates the server clock from its party.time answers and samples it again after a reconnect', async () => {
    const party = harness()
    await party.open()

    const [first] = party.sent('party.time')
    await vi.advanceTimersByTimeAsync(40)
    await party.receive({
      type: 'party.time',
      serverTime: serverInstant(Date.now() - 20),
      clientTime: first.clientTime,
    })
    expect(party.socket.clock.serverNow()).toBe(Date.now() + SERVER_AHEAD_MS)

    party.close()
    await vi.advanceTimersByTimeAsync(5_000)
    await party.open()
    expect(party.socket.clock.serverNow()).toBeNull()

    const afterReconnect = party.sent('party.time').pop()
    await vi.advanceTimersByTimeAsync(40)
    await party.receive({
      type: 'party.time',
      serverTime: serverInstant(Date.now() - 20, 6_000),
      clientTime: afterReconnect?.clientTime,
    })
    expect(party.socket.clock.serverNow()).toBe(Date.now() + 6_000)
    party.stop()
  })

  it.each([
    'party_ended',
    'party_ended_by_administrator',
  ])('forgets the party and stops sampling the clock when the %s notice ends the account\'s part in it', async notice => {
    const party = harness()
    await party.open()

    await party.receive({
      type: 'party.notice',
      sessionId: PARTY_ID,
      notice,
    })
    const samples = party.sent('party.time').length
    await vi.advanceTimersByTimeAsync(5_000)

    expect(store()).toMatchObject({
      sessionId: null,
      party: null,
      notice: {
        sessionId: PARTY_ID,
        notice,
      },
    })
    expect(party.sent('party.time')).toHaveLength(samples)
    party.stop()
  })

  it('forgets the party when the account leaves it in another tab, and follows a party the account joins elsewhere', async () => {
    const party = harness()
    await party.open()

    await party.receive({
      type: 'party.notice',
      sessionId: PARTY_ID,
      notice: 'left',
    })
    expect(store()).toMatchObject({
      sessionId: null,
      party: null,
    })

    const jam = partyState({ publicId: OTHER_PARTY_ID, kind: 'jam', revision: 1 })
    server.parties = [jam]
    await party.receive({
      type: 'party.notice',
      sessionId: jam.publicId,
      notice: 'joined',
    })

    expect(store().sessionId).toBe(jam.publicId)
    expect(store().party?.kind).toBe('jam')
    expect(party.sent('party.join').pop()).toEqual({
      type: 'party.join',
      sessionId: jam.publicId,
    })
    party.stop()
  })

  it('forgets a party an administrator ended and keeps the notice saying so', async () => {
    const party = harness()
    await party.open()

    await party.receive({
      type: 'party.notice',
      sessionId: PARTY_ID,
      notice: 'party_ended_by_administrator',
    })

    expect(store()).toMatchObject({
      sessionId: null,
      party: null,
      notice: {
        sessionId: PARTY_ID,
        notice: 'party_ended_by_administrator',
      },
    })
    party.stop()
  })

  it('records who leaves the followed party and why, and drops member events of other parties', async () => {
    const party = harness()
    await party.open()

    await party.receive({
      type: 'party.member_event',
      sessionId: PARTY_ID,
      action: 'leave',
      userId: 'memberBen000000000002',
      reason: 'removed_by_administrator',
    })
    expect(store().memberEvent).toMatchObject({
      action: 'leave',
      userId: 'memberBen000000000002',
      reason: 'removed_by_administrator',
    })

    await party.receive({
      type: 'party.member_event',
      sessionId: PARTY_ID,
      action: 'leave',
      userId: 'memberCleo00000000003',
    })
    expect(store().memberEvent).toMatchObject({
      userId: 'memberCleo00000000003',
      reason: null,
    })

    await party.receive({
      type: 'party.member_event',
      sessionId: OTHER_PARTY_ID,
      action: 'leave',
      userId: 'memberDan000000000004',
      reason: 'left',
    })
    expect(store().memberEvent?.userId).toBe('memberCleo00000000003')
    party.stop()
  })

  it('records a refusal the server names', async () => {
    const party = harness()
    await party.open()

    await party.receive({
      type: 'error',
      message: 'The party has ended.',
      reason: 'party_ended',
    })

    expect(store().refusal).toMatchObject({
      reason: 'party_ended',
      message: 'The party has ended.',
    })
    party.stop()
  })

  it('keeps a stored refusal when an error names a reason that is no party refusal', async () => {
    const party = harness()
    await party.open()
    await party.receive({
      type: 'error',
      message: 'The party has ended.',
      reason: 'party_ended',
    })

    await party.receive({
      type: 'error',
      message: 'room.leave requires a non-empty "room" field',
      reason: 'invalid_message',
    })

    expect(store().refusal).toMatchObject({
      reason: 'party_ended',
      message: 'The party has ended.',
      sequence: 1,
    })

    await party.receive({
      type: 'error',
      message: 'The party is full.',
      reason: 'party_full',
    })

    expect(store().refusal).toMatchObject({
      reason: 'party_full',
      message: 'The party is full.',
      sequence: 2,
    })
    party.stop()
  })

  it('sends commands, steps and reports for the followed party, and nothing while the socket is closed', async () => {
    const party = harness()
    await party.open()

    const requestId = party.socket.command({
      action: 'seek',
      position: 30,
    })
    const step = party.socket.stepOut()
    const sent = party.socket.report({
      deviceId: 'tab-anna',
      health: 'in_sync',
      itemId: 'itemArrival0000000001',
      position: 130.2,
      drift: 0.04,
      loaded: true,
    })

    expect(requestId).toMatch(/^[0-9a-f-]{36}$/)
    expect(party.sent('party.command')).toEqual([{
      type: 'party.command',
      sessionId: PARTY_ID,
      requestId,
      action: 'seek',
      position: 30,
    }])
    expect(party.sent('party.step')).toEqual([{
      type: 'party.step',
      sessionId: PARTY_ID,
      requestId: step,
    }])
    expect(sent).toBe(true)
    expect(party.sent('party.report')).toEqual([{
      type: 'party.report',
      sessionId: PARTY_ID,
      deviceId: 'tab-anna',
      health: 'in_sync',
      itemId: 'itemArrival0000000001',
      position: 130.2,
      drift: 0.04,
      loaded: true,
    }])

    party.close()
    expect(party.socket.command({ action: 'pause' })).toBeNull()
    expect(party.sent('party.command')).toHaveLength(1)
    party.stop()
  })

  it('sends a command again that the server had no time for, and then says that nothing changed', async () => {
    const party = harness()
    await party.open()
    const dropped = (requestId: string | null) => party.receive({
      type: 'error',
      message: 'Too many messages are waiting',
      reason: 'rate_limited',
      requestId,
    })

    const requestId = party.socket.command({ action: 'pause' })
    for (let times = 1; times <= 3; times += 1) {
      await dropped(requestId)
      expect(party.sent('party.command')).toHaveLength(times)
      await vi.advanceTimersByTimeAsync(1_000)
      expect(party.sent('party.command')).toHaveLength(times + 1)
    }
    expect(new Set(party.sent('party.command').map(message => message.requestId))).toEqual(new Set([requestId]))
    expect(store().refusal).toBeNull()

    await dropped(requestId)
    await vi.advanceTimersByTimeAsync(5_000)
    expect(party.sent('party.command')).toHaveLength(4)
    expect(store().refusal).toMatchObject({
      reason: 'rate_limited',
      sequence: 1,
    })
    party.stop()
  })

  it('does not send an earlier command again behind a later one, nor what another feature sent', async () => {
    const party = harness()
    await party.open()
    const dropped = (requestId: string | null) => party.receive({
      type: 'error',
      message: 'Too many messages are waiting',
      reason: 'rate_limited',
      requestId,
    })

    const earlier = party.socket.stepOut()
    const later = party.socket.returnToParty()
    await dropped(earlier)
    await dropped(crypto.randomUUID())
    await vi.advanceTimersByTimeAsync(5_000)
    expect(party.sent('party.step')).toHaveLength(1)
    expect(party.sent('party.return')).toHaveLength(1)
    expect(store().refusal).toMatchObject({ sequence: 1 })

    await party.receive({
      type: 'party.state',
      sessionId: PARTY_ID,
      requestId: later,
      party: partyState({ revision: 4 }),
    })
    await dropped(later)
    await vi.advanceTimersByTimeAsync(5_000)
    expect(party.sent('party.return')).toHaveLength(1)
    party.stop()
  })

  it('says that a dropped command was not made when a later one takes its place', async () => {
    const party = harness()
    await party.open()
    const dropped = (requestId: string | null) => party.receive({
      type: 'error',
      message: 'Too many messages are waiting',
      reason: 'rate_limited',
      requestId,
    })

    const seek = party.socket.command({
      action: 'seek',
      position: 90,
    })
    await dropped(seek)
    expect(store().refusal).toBeNull()
    party.socket.command({ action: 'pause' })
    expect(store().refusal).toMatchObject({
      reason: 'rate_limited',
      sequence: 1,
    })
    await vi.advanceTimersByTimeAsync(5_000)
    expect(party.sent('party.command').map(message => message.action)).toEqual(['seek', 'pause'])
    expect(store().refusal).toMatchObject({ sequence: 1 })
    party.stop()
  })

  it('reports a repeated command once when the server drops it again behind a later one', async () => {
    const party = harness()
    await party.open()
    const dropped = (requestId: string | null) => party.receive({
      type: 'error',
      message: 'Too many messages are waiting',
      reason: 'rate_limited',
      requestId,
    })

    const seek = party.socket.command({
      action: 'seek',
      position: 90,
    })
    await dropped(seek)
    await vi.advanceTimersByTimeAsync(1_000)
    party.socket.command({ action: 'pause' })
    expect(store().refusal).toBeNull()
    await dropped(seek)
    await vi.advanceTimersByTimeAsync(5_000)
    expect(party.sent('party.command').map(message => message.action)).toEqual(['seek', 'seek', 'pause'])
    expect(store().refusal).toMatchObject({ sequence: 1 })
    party.stop()
  })

  it('does not repeat a command on the next connection', async () => {
    const party = harness()
    await party.open()

    const requestId = party.socket.stepOut()
    await party.receive({
      type: 'error',
      message: 'Too many messages are waiting',
      reason: 'rate_limited',
      requestId,
    })
    party.close()
    await party.open()
    await vi.advanceTimersByTimeAsync(5_000)

    expect(party.sent('party.step')).toHaveLength(1)
    party.stop()
  })

  it('asks for the room again until the server answers', async () => {
    const party = harness()
    await party.open()

    await vi.advanceTimersByTimeAsync(10_000)
    expect(party.sent('party.join')).toHaveLength(2)
    await party.receive({
      type: 'party.joined',
      sessionId: PARTY_ID,
      role: 'member',
    })
    await vi.advanceTimersByTimeAsync(60_000)
    expect(party.sent('party.join')).toHaveLength(2)

    party.socket.playHere('tab-anna')
    await party.receive({
      type: 'error',
      message: 'The party is full.',
      reason: 'party_full',
    })
    await vi.advanceTimersByTimeAsync(60_000)
    expect(party.sent('party.join')).toHaveLength(3)

    party.socket.playHere('tab-anna')
    await vi.advanceTimersByTimeAsync(60_000)
    expect(party.sent('party.join')).toHaveLength(7)
    party.stop()
  })

  it('asks for the room without the device after a later command, which the device would undo', async () => {
    const party = harness()
    await party.open()

    party.socket.playHere('tab-anna')
    await vi.advanceTimersByTimeAsync(1_000)
    party.socket.stepOut()
    await vi.advanceTimersByTimeAsync(10_000)

    expect(party.sent('party.join').slice(1)).toEqual([
      {
        type: 'party.join',
        sessionId: PARTY_ID,
        deviceId: 'tab-anna',
      },
      {
        type: 'party.join',
        sessionId: PARTY_ID,
      },
    ])
    party.stop()
  })

  it('names this device as the following one only when asked to play here', async () => {
    const party = harness()
    await party.open()

    expect(party.socket.playHere('tab-anna')).toBe(true)

    expect(party.sent('party.join')).toEqual([
      {
        type: 'party.join',
        sessionId: PARTY_ID,
      },
      {
        type: 'party.join',
        sessionId: PARTY_ID,
        deviceId: 'tab-anna',
      },
    ])
    party.stop()
  })

  it('stops when the account changes, and an open after that reads nothing', async () => {
    const party = harness()
    await party.open()
    api.index.mockClear()

    synchronizeOwnership('principal-bjorn')
    await party.open()

    expect(api.index).not.toHaveBeenCalled()
    expect(store().party).toBeNull()
    expect(party.release).toHaveBeenCalledTimes(1)
  })
})
