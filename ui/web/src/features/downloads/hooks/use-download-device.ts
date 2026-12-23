import { useCallback } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { getDownloadBridge } from '../services/download-bridge'
import { resolveDownloadDeviceId } from '../services/device-registration'

/** The public ID of this desktop among the member's devices; null until it is known. */
export function useDownloadDevice() {
  const bridge = getDownloadBridge()
  const client = useQueryClient()
  const { data } = useQuery({
    queryKey: ['/api/devices', 'download-device'],
    enabled: Boolean(bridge),
    retry: false,
    staleTime: 5 * 60 * 1000,
    queryFn: ({ signal }) => resolveDownloadDeviceId(signal),
  })
  const deviceId = data ?? null

  /** Looks the device up again when it is not known yet, and rejects when it cannot be registered. */
  const ensureDeviceId = useCallback(async () => {
    if (deviceId !== null) return deviceId
    const resolved = await resolveDownloadDeviceId()
    client.setQueryData(['/api/devices', 'download-device'], resolved)
    return resolved
  }, [client, deviceId])

  return { deviceId, ensureDeviceId }
}
