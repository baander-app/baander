import {
  getDeviceList,
  postDeviceRegister,
  type GetDeviceList200,
} from '@/shared/api-client/gen/endpoints'
import { getDeviceId, getDeviceName } from '@/features/session/utils/device-id'

function registeredDeviceId(devices: GetDeviceList200, deviceId: string): string | null {
  const match = devices.data?.find(device => device.deviceId === deviceId)
  return match?.publicId ?? null
}

/** Finds this renderer's device token on the account's devices, registering it when it is new. */
export async function resolveDownloadDeviceId(signal?: AbortSignal): Promise<string> {
  const deviceId = getDeviceId()
  const first = await getDeviceList({ signal })
  const existing = registeredDeviceId(first, deviceId)
  if (existing !== null) return existing

  await postDeviceRegister({ deviceId, name: getDeviceName() }, { signal })
  const refreshed = await getDeviceList({ signal })
  const registered = registeredDeviceId(refreshed, deviceId)
  if (registered === null) throw new Error('This device could not be registered for downloads.')
  return registered
}
