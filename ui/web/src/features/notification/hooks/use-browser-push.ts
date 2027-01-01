import { useSyncExternalStore } from 'react'
import { useMutation } from '@tanstack/react-query'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useGetPushKey } from '@/shared/api-client/gen/endpoints'
import {
  PushTurnedOffError,
  turnOffPushMessages,
  turnOnPushMessages,
  UnknownPushServiceError,
} from '../push/push-messages'
import { pushSupport } from '../push/push-support'
import { usePushWish } from '../push/push-wish'

/** Why this browser cannot have push messages now. */
export type PushObstacle = 'unsupported' | 'needsHomeScreen' | 'blocked' | 'serverOff'
export type PushFailure = 'turnOn' | 'turnOff' | 'unknownService'

export interface BrowserPush {
  isOn: boolean
  isChanging: boolean
  obstacle: PushObstacle | null
  failure: PushFailure | null
  turn: (isOn: boolean) => void
}

interface PushChange {
  isOn: boolean
  /** The browser's question for the permission, when the change needs one. */
  permission: Promise<NotificationPermission> | null
}

/** Calls back when the member changes the permission in the browser itself. */
function subscribeToPermission(listener: () => void): () => void {
  let status: PermissionStatus | undefined
  let isOver = false
  navigator.permissions?.query({ name: 'notifications' }).then(answer => {
    if (isOver) return
    status = answer
    status.addEventListener('change', listener)
  }, () => {
    // A browser that does not watch the permission still tells it when the page is seen again.
  })
  document.addEventListener('visibilitychange', listener)

  return () => {
    isOver = true
    status?.removeEventListener('change', listener)
    document.removeEventListener('visibilitychange', listener)
  }
}

function currentPermission(): NotificationPermission {
  return 'Notification' in window ? Notification.permission : 'default'
}

function failureOf(error: Error | null, isOn: boolean | undefined): PushFailure | null {
  // The line about the server says it.
  if (error === null || error instanceof PushTurnedOffError) return null
  if (error instanceof UnknownPushServiceError) return 'unknownService'

  return isOn ? 'turnOn' : 'turnOff'
}

/** Push messages of the signed-in account in this browser. */
export function useBrowserPush(): BrowserPush {
  const account = useAuthStore(state => state.user?.publicId ?? null)
  const permission = useSyncExternalStore(subscribeToPermission, currentPermission)
  const isWanted = usePushWish(account)
  const support = pushSupport()
  const key = useGetPushKey({ query: { enabled: support === 'supported' } })
  const change = useMutation({
    scope: { id: 'browser-push' },
    mutationFn: async ({ permission }: PushChange) => {
      if (account === null) return
      await (permission ? turnOnPushMessages(account, permission) : turnOffPushMessages(account))
    },
    onError: error => {
      if (error instanceof PushTurnedOffError) return key.refetch()
    },
  })

  const obstacle = ((): PushObstacle | null => {
    if (support === 'needs-home-screen') return 'needsHomeScreen'
    if (support === 'unsupported') return 'unsupported'
    if (key.data?.data.publicKey === null) return 'serverOff'

    return permission === 'denied' ? 'blocked' : null
  })()

  return {
    isOn: obstacle === null && (change.isPending ? change.variables.isOn : isWanted && permission === 'granted'),
    isChanging: change.isPending,
    obstacle,
    failure: failureOf(change.error, change.variables?.isOn),
    // The question comes within the press itself: a browser does not ask its member a moment later.
    turn: isOn => change.mutate({ isOn, permission: isOn ? Notification.requestPermission() : null }),
  }
}
