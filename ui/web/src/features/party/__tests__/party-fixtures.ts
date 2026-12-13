import type { PartySessionResource } from '@/shared/api-client/gen/endpoints'

export const PARTY_ID = 'partyFriday0000000001'
export const OTHER_PARTY_ID = 'partySaturday00000002'
export const HOST_ID = 'hostAnna0000000000001'

/** A playing watch party at the revision, read at 20:00:00 on the server clock. */
export function partyState(overrides: Partial<PartySessionResource> = {}): PartySessionResource {
  return {
    publicId: PARTY_ID,
    kind: 'watch_party',
    hostUserId: HOST_ID,
    videoId: 'videoArrival000000001',
    maxMembers: 8,
    revision: 1,
    controlShared: false,
    waitForEveryone: true,
    playbackState: 'playing',
    anchorPosition: 120,
    anchorAt: '2026-12-12T19:59:50.000+00:00',
    currentPosition: 130,
    serverTime: '2026-12-12T20:00:00.000+00:00',
    stateDeadlineKind: null,
    stateDeadlineAt: null,
    currentItem: {
      publicId: 'itemArrival0000000001',
      mediaKind: 'video',
      mediaId: 'videoArrival000000001',
      state: 'queued',
      duration: 6960,
    },
    isActive: true,
    members: [],
    queue: [],
    createdAt: '2026-12-12T19:30:00+00:00',
    updatedAt: '2026-12-12T19:59:50+00:00',
    roomId: null,
    roomName: null,
    ...overrides,
  }
}
