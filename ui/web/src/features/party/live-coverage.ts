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
] as const satisfies readonly LiveCoverageDescriptor[]
