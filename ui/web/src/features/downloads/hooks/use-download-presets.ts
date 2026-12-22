import { useQuery } from '@tanstack/react-query'
import { getDownloadPresetList } from '@/shared/api-client/gen/endpoints'
import { getDownloadBridge } from '../services/download-bridge'

export function useDownloadPresets(deviceId: string | null) {
  const bridge = getDownloadBridge()
  return useQuery({
    queryKey: [`/api/devices/${encodeURIComponent(deviceId ?? '')}/download-presets`],
    enabled: Boolean(bridge && deviceId),
    retry: false,
    staleTime: 30_000,
    queryFn: async ({ signal }) => {
      if (!deviceId) return { data: [] }
      return getDownloadPresetList(deviceId, { signal })
    },
  })
}
