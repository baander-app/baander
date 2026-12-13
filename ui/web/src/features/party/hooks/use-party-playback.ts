import { useEffect } from 'react'
import { toast } from 'sonner'
import { useShallow } from 'zustand/react/shallow'
import { postPartyQueueAdd, postPartySessionLeave } from '@/shared/api-client/gen/endpoints'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { audioService } from '@/features/player/services/audio-service'
import { resolveMusicSource } from '@/features/player/services/music-delivery'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { useRadioStore } from '@/features/radio/stores/radio-store'
import { requestPlayback } from '@/features/session/services/playback-execution'
import {
  getPlaybackClientRequestId,
  pausePlaybackForRadio,
} from '@/features/session/services/playback-session-coordinator'
import { createLogger } from '@/shared/lib/logger'
import { partyMusicOutput, partyVideoOutput } from '../services/party-media-outputs'
import {
  activePartyPlaybackController,
  PartyPlaybackController,
  registerPartyPlaybackController,
  type PartyPlaybackPorts,
  type PendingStartChoice,
} from '../services/party-playback-controller'
import { registerPartyIntentRoute } from '../services/party-playback-hold'
import { activePartySocket } from '../services/party-socket'
import {
  usePartyPlaybackStore,
  type PartyPendingStart,
  type PartyPlaybackMode,
} from '../stores/party-playback-store'

const logger = createLogger('PartyPlayback')

/** The controller's reach into the personal player, the session and the party API. */
const browserPorts: PartyPlaybackPorts = {
  socket: activePartySocket,
  deviceId: getPlaybackClientRequestId,
  userId: () => useAuthStore.getState().user?.publicId ?? null,
  music: partyMusicOutput,
  video: partyVideoOutput,
  songSource: (element, songId, partyId, signal) => resolveMusicSource(
    element,
    songId,
    signal,
    undefined,
    undefined,
    partyId,
  ),
  pausePersonal: pausePlaybackForRadio,
  stopRadio: () => useRadioStore.getState().stopRadio(),
  resumeAudio: () => {
    audioService.resumeContextIfNeeded().catch((error: unknown) => {
      logger.warn('The audio output did not resume.', error)
    })
  },
  applyVolume: volume => usePlayerStore.getState().runtimeActions.applyPreferences({
    volume: volume * 100,
    muted: false,
  }),
  forward: requestPlayback,
  addToParty: async (partyId, item) => {
    await postPartyQueueAdd(partyId, {
      requestId: crypto.randomUUID(),
      item,
    })
  },
  leaveOverHttp: async partyId => {
    await postPartySessionLeave(partyId)
  },
  notify: (message, kind) => {
    if (kind === 'error') {
      toast.error(message)
    } else {
      toast.info(message)
    }
  },
}

/**
 * Runs the party playback controller beside the party socket, and makes it the route personal
 * playback intents meet first. The party runtime starts it once per socket.
 */
export function usePartyPlaybackRuntime(principal: string | null, ownership: unknown): void {
  useEffect(() => {
    if (principal === null) {
      return undefined
    }
    const controller = new PartyPlaybackController(browserPorts)
    const unregister = registerPartyPlaybackController(controller)
    const unroute = registerPartyIntentRoute(intent => controller.route(intent))
    const stop = controller.start()
    return () => {
      unroute()
      unregister()
      stop()
    }
  }, [principal, ownership])
}

export interface PartyPlaybackView {
  mode: PartyPlaybackMode
  needsGesture: boolean
  pendingStart: PartyPendingStart | null
}

/** This tab's part in the party's playback, for the player bar. */
export function usePartyPlayback(): PartyPlaybackView {
  return usePartyPlaybackStore(useShallow(state => ({
    mode: state.mode,
    needsGesture: state.needsGesture,
    pendingStart: state.pendingStart,
  })))
}

const reportFailure = (error: unknown) => {
  toast.error(error instanceof Error ? error.message : 'The party request failed.')
}

/** The controller's member actions, for the controls that ask for them. */
export const partyPlaybackActions = {
  playHere: (): void => {
    activePartyPlaybackController()?.playHere()
  },
  stepOut: (): void => {
    activePartyPlaybackController()?.stepOut()
  },
  backToParty: (): void => {
    activePartyPlaybackController()?.backToParty()
  },
  resumeFromGesture: (): void => {
    activePartyPlaybackController()?.resumeFromGesture()
  },
  leave: (): void => {
    activePartyPlaybackController()?.leave().catch(reportFailure)
  },
  resolvePendingStart: (choice: PendingStartChoice): void => {
    activePartyPlaybackController()?.resolvePendingStart(choice).catch(reportFailure)
  },
}
