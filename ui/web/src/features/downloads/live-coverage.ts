import type { LiveCoverageDescriptor } from '@/shared/live/coverage-types'

export const downloadsLiveCoverage = [
  {
    id: 'downloads.downloads',
    family: 'downloads',
    policy: {
      kind: 'stored',
      reason:
        'Download state, preparation progress, queue position, estimate results and prepared files change as media workers run; the desktop mirrors the list and its manifest through the Electron downloads bridge.',
    },
    audiences: ['user'],
    sourceTables: ['offline_downloads', 'download_estimates'],
    deploymentTables: [],
    sources: [
      '/api/downloads',
      '/api/downloads/{download}',
      '/api/downloads/choices',
      '/api/downloads/estimates',
      '/api/downloads/estimates/{estimate}',
      '/api/downloads/{download}/retry',
      '/api/downloads/{download}/fetched',
    ],
    keyVariants: [
      "['/api/downloads']",
      "['/api/downloads',{device,list}]",
      "['/api/downloads/choices',videoPublicId]",
      "['/api/downloads/${download}']",
    ],
    dependentFamilies: [],
    mirrors: [
      'desktop download manifest, local transfer state and offline progress queue through the Electron downloads bridge',
    ],
    responseCaches: ['authoritative-read'],
    consumers: [
      'src/features/downloads/hooks/use-downloads.ts#useGetDownloadList:generated',
      'src/features/downloads/hooks/use-downloads-runtime.ts#useGetDownloadList:generated',
      "src/features/downloads/components/DownloadDialog.tsx#useQuery:['/api/downloads/choices',videoPublicId]",
      'src/features/downloads/hooks/use-download-estimate.ts#getDownloadEstimateShow:generated',
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: [
        'src/features/downloads/__tests__/DownloadsPage.test.tsx',
        'src/features/downloads/__tests__/DownloadsRuntime.test.tsx',
        'src/features/downloads/__tests__/DownloadDialog.test.tsx',
      ],
    },
  },
  {
    id: 'downloads.presets',
    family: 'downloads',
    policy: {
      kind: 'demand',
      reason:
        'Saved download presets belong to one device and change only when that member saves, renames, deletes or marks one default; the dialog reads them when it opens.',
    },
    audiences: ['user'],
    sourceTables: [],
    deploymentTables: [],
    sources: ['/api/devices/{deviceId}/download-presets', '/api/devices/{deviceId}/download-presets/{presetId}'],
    keyVariants: ["['/api/devices/${deviceId}/download-presets']"],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      "src/features/downloads/hooks/use-download-presets.ts#useQuery:[`/api/devices/${encodeURIComponent(deviceId??'')}/download-presets`]",
      'src/features/downloads/hooks/use-download-presets.ts#getDownloadPresetList:generated',
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: ['src/features/downloads/__tests__/DownloadDialog.test.tsx'],
    },
  },
  {
    id: 'downloads.device',
    family: 'devices',
    policy: {
      kind: 'stored',
      reason:
        'The desktop resolves its registered device public ID from the account device list, registering its local device token when the account has not seen it yet.',
    },
    audiences: ['user'],
    sourceTables: ['devices'],
    deploymentTables: [],
    sources: ['[ `/api/devices` ]', '/api/devices'],
    keyVariants: ["['/api/devices','download-device']"],
    dependentFamilies: [],
    mirrors: [],
    responseCaches: ['authoritative-read'],
    consumers: [
      "src/features/downloads/hooks/use-download-device.ts#useQuery:['/api/devices','download-device']",
      'src/features/downloads/services/device-registration.ts#getDeviceList:generated',
    ],
    coverageVerification: ['tests/live-updates/coverage.test.ts'],
    behaviorVerification: {
      unitProofs: ['src/features/downloads/__tests__/DownloadDialog.test.tsx'],
    },
  },
] as const satisfies readonly LiveCoverageDescriptor[]
