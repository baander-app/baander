import { useQuery } from '@tanstack/react-query'
import { getDownloadBridge } from '../services/download-bridge'
import { resolveDownloadDeviceId } from '../services/device-registration'

export function useDownloadDevice() {
  const bridge = getDownloadBridge()
  const query = useQuery({
    queryKey: ['/api/devices', 'download-device'],
    enabled: Boolean(bridge),
    retry: false,
    staleTime: 5 * 60 * 1000,
    queryFn: ({ signal }) => resolveDownloadDeviceId(signal),
  })

  return {
    deviceId: query.data ?? null,
    isPending: query.isPending,
    isError: query.isError,
    refetch: query.refetch,
  }
}
