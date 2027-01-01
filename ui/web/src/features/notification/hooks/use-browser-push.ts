import { useRef, useState, useSyncExternalStore } from 'react'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useGetPushKey } from '@/shared/api-client/gen/endpoints'
import {
  PushTurnedOffError,
  turnOffPushMessages,
  turnOnPushMessages,
  UnknownPushServiceError,
} from '../push/push-messages'
import { currentPermission, subscribeToPermission } from '../push/push-permission'
import { pushSupport } from '../push/push-support'
import { usePushWish } from '../push/push-wish'
import { useReadOnOpen } from './use-read-on-open'

/** Why this browser cannot have push messages now. */
export type PushObstacle = 'unsupported' | 'needsHomeScreen' | 'blocked' | 'serverOff'
export type PushFailure = 'turnOn' | 'turnOff' | 'unknownService'

export interface BrowserPush {
  isOn: boolean
  isChanging: boolean
  obstacle: PushObstacle | null
  failure: PushFailure | null
  turn: (isOn: boolean) => Promise<void>
}

function failureOf(error: unknown, isOn: boolean): PushFailure | null {
  // The line about the server says it.
  if (error instanceof PushTurnedOffError) return null
  if (error instanceof UnknownPushServiceError) return 'unknownService'

  return isOn ? 'turnOn' : 'turnOff'
}

/**
 * Push messages of the signed-in account in this browser. The change is no mutation of the query client, whose
 * mutations wait for the server: without a connection the browser can still end its messages.
 */
export function useBrowserPush(): BrowserPush {
  const account = useAuthStore(state => state.user?.publicId ?? null)
  const permission = useSyncExternalStore(subscribeToPermission, currentPermission)
  const isWanted = usePushWish(account)
  const support = pushSupport()
  const key = useGetPushKey({ query: { enabled: support === 'supported' } })
  useReadOnOpen(key, support === 'supported')
  /** What the change that runs turns the messages to. */
  const [target, setTarget] = useState<boolean | null>(null)
  const [failure, setFailure] = useState<PushFailure | null>(null)
  const presses = useRef(0)

  const turn = async (isOn: boolean) => {
    if (account === null) return
    const press = ++presses.current
    const isLatest = () => presses.current === press
    setFailure(null)
    // The question comes within the press itself: a browser does not ask its member a moment later. Until it is
    // answered the messages are off, and another press asks again.
    if (isOn && await Notification.requestPermission() !== 'granted') return
    if (!isLatest()) return
    setTarget(isOn)
    try {
      await (isOn ? turnOnPushMessages(account) : turnOffPushMessages(account))
    } catch (error) {
      if (error instanceof PushTurnedOffError) await key.refetch()
      if (isLatest()) setFailure(failureOf(error, isOn))
    }
    if (isLatest()) setTarget(null)
  }

  const obstacle = ((): PushObstacle | null => {
    if (support === 'needs-home-screen') return 'needsHomeScreen'
    if (support === 'unsupported') return 'unsupported'
    if (key.data?.data.publicKey === null) return 'serverOff'

    return permission === 'denied' ? 'blocked' : null
  })()

  return {
    isOn: obstacle === null && (target ?? (isWanted && permission === 'granted')),
    isChanging: target !== null,
    obstacle,
    failure,
    turn,
  }
}
