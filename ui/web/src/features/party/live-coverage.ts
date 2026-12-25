import type { LiveCoverageDescriptor } from '@/shared/live/coverage-types'

export const partyLiveCoverage = [
  {
    id: 'party.followed-party',
    family: 'sessions',
    policy: {
      kind: 'demand',
      reason: 'Party tables are excluded from live capture. The party socket reads the account\'s party and its state over HTTP every time the socket opens, then applies pushed party.state messages, keeping the highest revision.',
    },
    audiences: ['user'],
    sourceTables: [],
    deploymentTables: [],
    sources: ['/api/party/sessions/', '/api/party/sessions/{publicId}'],
    keyVariants: [],
    dependentFamilies: [],
    mirrors: ['The party store holds the followed party\'s latest state. It is never persisted and is cleared when the signed-in principal changes.'],
    responseCaches: ['authoritative-read'],
    consumers: [
      'src/features/party/services/party-socket.ts#getPartySessionIndex:generated',
      'src/features/party/services/party-socket.ts#getPartySessionShow:generated',
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'src/features/party/__tests__/party-socket.test.ts',
        'src/features/party/__tests__/party-store.test.ts',
      ],
    },
  },
  {
    id: 'party.panel-reads',
    family: 'sessions',
    policy: {
      kind: 'demand',
      reason: 'Party tables are excluded from live capture. The host\'s join requests are read again when the host\'s socket hears a request or its withdrawal, and after every reconnect; a people search reads as the host types; an ended party\'s recap does not change.',
    },
    audiences: ['user'],
    sourceTables: [],
    deploymentTables: [],
    sources: [
      '/api/party/sessions/{publicId}/requests/',
      '/api/party/people',
      '/api/party/sessions/{publicId}/recap',
    ],
    keyVariants: [
      'getGetPartyJoinRequestIndexQueryKey(sessionId)',
      'getGetPartyPeopleSearchQueryKey({ q })',
      'getGetPartyRecapShowQueryKey(publicId)',
    ],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      'src/features/party/hooks/use-party-join-requests.ts#useGetPartyJoinRequestIndex:generated',
      'src/features/party/components/PartyInvite.tsx#useGetPartyPeopleSearch:generated',
      'src/features/party/components/PartyRecap.tsx#useGetPartyRecapShow:generated',
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'src/features/party/components/__tests__/PartyPanel.test.tsx',
        'src/features/party/components/__tests__/PartyAnnouncer.test.tsx',
        'src/features/party/components/__tests__/PartyRecap.test.tsx',
      ],
    },
  },
  {
    id: 'party.link-reads',
    family: 'sessions',
    policy: {
      kind: 'demand',
      reason: 'Party tables are excluded from live capture. The link page reads where the user stands with the party when it opens, after each of the user\'s own requests, when the user\'s socket hears a notice about that party, and when a request to join lapses; the invitations view reads the user\'s pending invitations when it opens, after a refused join and after a decline.',
    },
    audiences: ['user'],
    sourceTables: [],
    deploymentTables: [],
    sources: [
      '/api/party/sessions/{publicId}/preview',
      '/api/party/sessions/invitations',
    ],
    keyVariants: [
      'getGetPartySessionPreviewQueryKey(publicId)',
      'getGetPartySessionInvitationsQueryKey()',
    ],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      'src/features/party/pages/PartyLinkPage.tsx#useGetPartySessionPreview:generated',
      'src/features/party/pages/PartyInvitationsPage.tsx#useGetPartySessionInvitations:generated',
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'src/features/party/pages/__tests__/PartyLinkPage.test.tsx',
        'src/features/party/pages/__tests__/PartyInvitationsPage.test.tsx',
      ],
    },
  },
  {
    id: 'party.room-link',
    family: 'sessions',
    policy: {
      kind: 'sampled',
      intervalMs: 5000,
      reason: 'Party tables are excluded from live capture, and no socket tells a user outside a room\'s party that a party started in it. The room link samples the room while it is visible, reads it again when the window takes focus, after each of the user\'s own requests, when the user\'s socket hears a notice about the room\'s party, and when a request to join lapses.',
    },
    audiences: ['user'],
    sourceTables: [],
    deploymentTables: [],
    sources: ['/api/party/rooms/{publicId}/preview'],
    keyVariants: ['getGetPartyRoomPreviewQueryKey(publicId)'],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: ['src/features/party/pages/PartyRoomPage.tsx#useGetPartyRoomPreview:generated'],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'src/features/party/hooks/__tests__/party-sampling.test.ts',
        'src/features/party/pages/__tests__/PartyRoomPage.test.tsx',
      ],
    },
  },
  {
    id: 'party.sent-invitations',
    family: 'sessions',
    policy: {
      kind: 'sampled',
      intervalMs: 5000,
      reason: 'Party tables are excluded from live capture, and no socket tells the host that an invitee declined. The host\'s party panel samples the party\'s invitations while it is visible and reads them again after each invite and withdrawal.',
    },
    audiences: ['user'],
    sourceTables: [],
    deploymentTables: [],
    sources: ['/api/party/sessions/{publicId}/invitations/'],
    keyVariants: ['getGetPartyInvitationIndexQueryKey(sessionId)'],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: ['src/features/party/components/PartyInvite.tsx#useGetPartyInvitationIndex:generated'],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'src/features/party/hooks/__tests__/party-sampling.test.ts',
        'src/features/party/components/__tests__/PartyInvite.test.tsx',
      ],
    },
  },
  {
    id: 'party.room-reads',
    family: 'sessions',
    policy: {
      kind: 'demand',
      reason: 'Party tables are excluded from live capture. The user\'s rooms are read when a view that offers starting a party, the room list or a room link opens, and after each change the user makes to them; the people a room remembers when the room list opens and after a Forget; a room\'s past parties when its link opens and when the party running in it changes.',
    },
    audiences: ['user'],
    sourceTables: [],
    deploymentTables: [],
    sources: [
      '/api/party/rooms',
      '/api/party/rooms/{publicId}/members',
      '/api/party/rooms/{publicId}/recaps',
    ],
    keyVariants: [
      'getGetPartyRoomIndexQueryKey()',
      'getGetPartyRoomMemberIndexQueryKey(publicId)',
      'getGetPartyRoomRecapsQueryKey(publicId)',
    ],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      'src/features/party/hooks/use-party-rooms.ts#useGetPartyRoomIndex:generated',
      'src/features/party/pages/PartyRoomsPage.tsx#useGetPartyRoomMemberIndex:generated',
      'src/features/party/pages/PartyRoomPage.tsx#useGetPartyRoomRecaps:generated',
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'src/features/party/hooks/__tests__/party-sampling.test.ts',
        'src/features/party/pages/__tests__/PartyRoomsPage.test.tsx',
        'src/features/party/pages/__tests__/PartyRoomPage.test.tsx',
      ],
    },
  },
] as const satisfies readonly LiveCoverageDescriptor[]
