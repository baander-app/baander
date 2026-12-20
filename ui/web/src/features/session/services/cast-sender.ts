import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { useCastSenderStore } from '../stores/cast-sender-store'

export const CAST_NAMESPACE = 'urn:x-cast:app.baander.playback'

interface CastMessageEvent {
  data: unknown
  senderId?: string
}

interface CastDevice {
  friendlyName?: string
  deviceId?: string
}

interface CastSession {
  getCastDevice?: () => CastDevice
  sendMessage: (namespace: string, message: string, success?: () => void, error?: () => void) => void
  addMessageListener: (namespace: string, listener: (namespace: string, message: string) => void) => void
  addUpdateListener?: (listener: (isAlive: boolean) => void) => void
  endSession: (stopCasting: boolean) => void
}

interface CastContext {
  setOptions: (options: { receiverApplicationId: string; autoJoinPolicy: string; androidReceiverCompatible?: boolean }) => void
  requestSession: () => Promise<CastSession | void>
  getCurrentSession?: () => CastSession | null
  endCurrentSession?: (stopCasting: boolean) => void
}

interface CastFramework {
  CastContext: {
    getInstance: () => CastContext
  }
}

interface CastWindow extends Window {
  cast?: { framework?: CastFramework }
  chrome?: { cast?: { isAvailable?: boolean } }
  __onGCastApiAvailable?: (available: boolean) => void
}

interface GrantResponse {
  data: {
    id: string
    token?: string
    renewalToken?: string
    url?: string
    mediaKind: 'song' | 'video'
    mediaPublicId: string
  }
}

interface CastLoadMessage {
  type: 'load'
  grantId: string
  renewalToken: string
  renewalUrl: string
  url: string
  title: string
  mediaKind: 'song' | 'video'
  position: number
  paused: boolean
}

export interface CastMediaRequest {
  destinationId: string
  mediaKind: 'song' | 'video'
  mediaPublicId: string
  position?: number
  paused?: boolean
}

let activeSession: CastSession | null = null
let sdkPromise: Promise<void> | null = null

export function castReceiverAppId(): string | null {
  const configured = import.meta.env.VITE_CAST_RECEIVER_APP_ID
  return typeof configured === 'string' && configured.trim() !== '' ? configured.trim() : null
}

/** Cast sender is available to Chromium browsers when a custom receiver application id is configured. */
export function supportsCastSender(): boolean {
  if (castReceiverAppId() === null) return false
  if (typeof window === 'undefined') return false
  const castWindow = window as CastWindow
  if (castWindow.cast?.framework?.CastContext) return true
  if (castWindow.chrome?.cast?.isAvailable === false) return false
  return /Chrome|Chromium/.test(navigator.userAgent)
}

/** Load the Cast Web Sender SDK on first use; tests provide the framework directly. */
export function loadCastSender(): Promise<void> {
  const castWindow = window as CastWindow
  if (castWindow.cast?.framework?.CastContext) {
    useCastSenderStore.setState({ supported: true })
    return Promise.resolve()
  }
  if (sdkPromise !== null) return sdkPromise
  sdkPromise = new Promise<void>((resolve, reject) => {
    const timeout = window.setTimeout(() => {
      sdkPromise = null
      reject(new Error('The Cast sender library did not load.'))
    }, 10_000)
    castWindow.__onGCastApiAvailable = (available: boolean) => {
      window.clearTimeout(timeout)
      sdkPromise = null
      if (available && castWindow.cast?.framework?.CastContext) {
        useCastSenderStore.setState({ supported: true })
        resolve()
        return
      }
      reject(new Error('Cast is not available in this browser.'))
    }
    const script = document.createElement('script')
    script.src = 'https://www.gstatic.com/cv/js/sender/v1/cast_sender.js?loadCastFramework=1'
    script.async = true
    script.onerror = () => {
      window.clearTimeout(timeout)
      sdkPromise = null
      reject(new Error('The Cast sender library could not be loaded.'))
    }
    document.head.appendChild(script)
  })
  return sdkPromise
}

function resetCast(): void {
  activeSession = null
  useCastSenderStore.setState({ connected: false, receiverName: null })
}

/** Route the current media item to a Chromecast receiver through the custom CAF receiver app. */
export async function castPlaybackMedia(request: CastMediaRequest): Promise<void> {
  if (!supportsCastSender()) throw new Error('Cast is not available in this browser.')
  useCastSenderStore.setState({ error: null })
  const response = await AXIOS_INSTANCE.post<GrantResponse>('/api/receiver-grants', {
    destinationId: request.destinationId,
    mediaKind: request.mediaKind,
    mediaPublicId: request.mediaPublicId,
    delivery: 'original',
  })
  const grant = response.data.data
  if (!grant.token || !grant.url || !grant.renewalToken) throw new Error('The server did not return a receiver grant.')
  await loadCastSender()
  const castWindow = window as CastWindow
  const context = castWindow.cast?.framework?.CastContext.getInstance()
  if (!context) throw new Error('Cast is not available in this browser.')
  context.setOptions({
    receiverApplicationId: castReceiverAppId() ?? '',
    autoJoinPolicy: 'origin_scoped',
    androidReceiverCompatible: false,
  })
  const requested = await context.requestSession()
  const session = requested && typeof requested === 'object' && 'sendMessage' in requested
    ? requested as CastSession
    : context.getCurrentSession?.() ?? null
  if (session === null) throw new Error('No Cast receiver was selected.')
  activeSession = session
  session.addMessageListener(CAST_NAMESPACE, (_namespace, raw) => {
    if (raw.trim() === '') return
    try {
      const message = JSON.parse(raw) as CastMessageEvent
      const data = message.data
      if (data && typeof data === 'object' && 'error' in data && typeof (data as { error?: unknown }).error === 'string') {
        useCastSenderStore.setState({ error: (data as { error: string }).error })
      }
    } catch {
      // Receiver messages are advisory; malformed frames leave the active route intact.
    }
  })
  session.addUpdateListener?.((alive) => { if (!alive) resetCast() })
  const renewalUrl = new URL(`/api/receiver-grants/${encodeURIComponent(grant.id)}/renew-with-token`, window.location.origin).toString()
  const load: CastLoadMessage = {
    type: 'load',
    grantId: grant.id,
    renewalToken: grant.renewalToken,
    renewalUrl,
    url: new URL(grant.url, window.location.origin).toString(),
    title: request.mediaKind === 'song' ? 'Bånder music' : 'Bånder video',
    mediaKind: request.mediaKind,
    position: request.position ?? 0,
    paused: request.paused ?? false,
  }
  session.sendMessage(CAST_NAMESPACE, JSON.stringify(load), undefined, () => {
    useCastSenderStore.setState({ error: 'The Cast receiver did not accept playback.' })
  })
  const receiverName = session.getCastDevice?.().friendlyName ?? 'Cast receiver'
  useCastSenderStore.setState({ supported: true, connected: true, receiverName, error: null })
}

/** Send a playback control to the active custom Cast receiver. */
export function sendCastCommand(command: { type: 'play' | 'pause' | 'seek' | 'stop' | 'volume'; position?: number; volume?: number }): boolean {
  if (activeSession === null) return false
  activeSession.sendMessage(CAST_NAMESPACE, JSON.stringify(command))
  if (command.type === 'stop') stopCast()
  return true
}

/** End the active Cast session and release the receiver. */
export function stopCast(): void {
  if (activeSession !== null) {
    activeSession.sendMessage(CAST_NAMESPACE, JSON.stringify({ type: 'stop' }))
    activeSession.endSession(true)
  }
  resetCast()
}

/** Test-only reset for the module-level Cast session. */
export function resetCastSenderForTests(): void {
  activeSession = null
  sdkPromise = null
  useCastSenderStore.setState({ supported: false, connected: false, receiverName: null, error: null })
}
