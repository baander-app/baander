import { isAxiosError } from 'axios'
import { postPushSubscribe } from '@/shared/api-client/gen/endpoints'

/** `outdated`: the address belongs to another account, or the browser subscribed with a key that the server replaced. */
export type RegistrationRefusal = 'outdated' | 'unknown-service'

/**
 * Tells the server where messages of the signed-in account go, and with which of its keys the browser subscribed.
 * Answers why it refused, or null.
 */
export async function registerSubscription(
  subscription: PushSubscription,
  applicationServerKey: string,
): Promise<RegistrationRefusal | null> {
  const { keys } = subscription.toJSON()
  try {
    await postPushSubscribe({
      endpoint: subscription.endpoint,
      keys: { p256dh: keys?.p256dh, auth: keys?.auth },
      contentEncoding: 'aes128gcm',
      applicationServerKey,
    })

    return null
  } catch (error) {
    const refusal = refusalOf(error)
    if (refusal === null) throw error

    return refusal
  }
}

/** A 422 that names fields is about the data; the one for a push service that the server does not know names none. */
function refusalOf(error: unknown): RegistrationRefusal | null {
  if (!isAxiosError<{ error?: { details?: object } }>(error)) return null
  const { status, data } = error.response ?? {}
  if (status === 409) return 'outdated'

  return status === 422 && Object.keys(data?.error?.details ?? {}).length === 0 ? 'unknown-service' : null
}
