import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { advanceAuthorization, synchronizeOwnership } from '@/shared/live/ownership'
import { usePartyStore } from '../stores/party-store'
import { OTHER_PARTY_ID, PARTY_ID, partyState } from './party-fixtures'

function store() {
  return usePartyStore.getState()
}

beforeEach(() => {
  synchronizeOwnership('principal-anna')
  store().reset()
  store().follow(PARTY_ID)
})

afterEach(() => {
  synchronizeOwnership(null)
  vi.restoreAllMocks()
})

describe('party store', () => {
  it('ignores a state with an older revision than the one it holds', () => {
    expect(store().applyState(partyState({ revision: 5 }))).toBe(true)

    expect(store().applyState(partyState({
      revision: 4,
      playbackState: 'paused',
    }))).toBe(false)

    expect(store().party).toMatchObject({
      revision: 5,
      playbackState: 'playing',
    })
  })

  it('takes a later read of the revision it holds', () => {
    store().applyState(partyState({ revision: 5 }))

    store().applyState(partyState({
      revision: 5,
      serverTime: '2026-12-12T20:00:02.000+00:00',
      currentPosition: 132,
    }))

    expect(store().party?.currentPosition).toBe(132)
  })

  it('ignores the state of a party it does not follow', () => {
    expect(store().applyState(partyState({ publicId: OTHER_PARTY_ID }))).toBe(false)

    expect(store().party).toBeNull()
  })

  it('starts over for another party', () => {
    store().applyState(partyState({ revision: 9 }))

    store().follow(OTHER_PARTY_ID)
    store().applyState(partyState({
      publicId: OTHER_PARTY_ID,
      revision: 2,
    }))

    expect(store().party).toMatchObject({
      publicId: OTHER_PARTY_ID,
      revision: 2,
    })
  })

  it('forgets the party when a notice ends this account\'s part in it', () => {
    store().applyState(partyState())

    store().receiveNotice(PARTY_ID, 'removed')

    expect(store().sessionId).toBeNull()
    expect(store().party).toBeNull()
    expect(store().notice).toMatchObject({
      sessionId: PARTY_ID,
      notice: 'removed',
    })
  })

  it('keeps the party for a notice about a request to join it, and counts each notice', () => {
    store().applyState(partyState())

    store().receiveNotice(PARTY_ID, 'join_request')
    const first = store().notice?.sequence
    store().receiveNotice(PARTY_ID, 'join_request')

    expect(store().party?.publicId).toBe(PARTY_ID)
    expect(store().notice?.notice).toBe('join_request')
    expect(store().notice?.sequence).toBe((first ?? 0) + 1)
  })

  it('is cleared when the account signs out', () => {
    store().applyState(partyState())
    store().setConnected(true)
    store().receiveRefusal('party_ended', 'The party has ended.')

    synchronizeOwnership(null)

    expect(store()).toMatchObject({
      sessionId: null,
      party: null,
      connected: false,
      notice: null,
      refusal: null,
    })
  })

  it('keeps the party when only the account\'s authorization changes', () => {
    store().applyState(partyState())

    advanceAuthorization()

    expect(store().party?.publicId).toBe(PARTY_ID)
  })

  it('writes nothing to browser storage', () => {
    const local = vi.spyOn(localStorage, 'setItem')
    const session = vi.spyOn(sessionStorage, 'setItem')

    store().applyState(partyState({
      queue: [{
        publicId: 'itemArrival0000000001',
        mediaKind: 'video',
        mediaId: 'videoArrival000000001',
        state: 'queued',
        title: 'Arrival',
        subtitle: null,
        addedBy: null,
        addedByName: 'Anna',
      }],
    }))
    store().receiveNotice(PARTY_ID, 'join_request')

    expect(local).not.toHaveBeenCalled()
    expect(session).not.toHaveBeenCalled()
  })
})
