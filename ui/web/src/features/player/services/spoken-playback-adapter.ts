import { useRadioStore } from '@/features/radio/stores/radio-store'
import type { PlaybackExecutionAdapter, PlaybackObservation } from '@/features/session/services/playback-execution'
import type { PlaybackCommandResource, SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { usePlayerStore } from '../stores/player-store'
import type { SpokenPlayer } from './spoken-player'

/**
 * How long a command waits for a file. The server gives a command up after 20 seconds, and copying or
 * converting a file can take longer: the command is then answered as carried out, and play begins later.
 */
const PATIENCE_MS = 8_000

interface SpokenPlaybackPorts {
  player: SpokenPlayer
  item(itemId: string, signal: AbortSignal): Promise<SpokenItemResource>
  /** Whether the browser keeps the sound in this tab, so that a page that was lost cannot go on elsewhere. */
  recoversLocally: boolean
}

/** Carries out the playback session's commands for books and episodes. */
export function createSpokenPlaybackAdapter({ player, item, recoversLocally }: SpokenPlaybackPorts): PlaybackExecutionAdapter {
  type Payload = PlaybackCommandResource['payload']

  const observe = (): PlaybackObservation => {
    const { muted, volume } = usePlayerStore.getState()

    return { ...player.observe(), volume: muted ? 0 : volume / 100 }
  }
  const setVolume = (volume: number) => {
    usePlayerStore.getState().runtimeActions.applyPreferences({ volume: volume * 100, muted: false })
  }
  const open = async ({ media, position, rate, desiredState }: Payload, signal: AbortSignal) => {
    if (media?.kind !== 'spoken') throw new Error('No book or episode was selected.')
    // Another item stops now: this one can take long, or fail.
    if (desiredState !== 'playing' || !player.holdsItem(media.publicId)) player.pause()
    const opened = await item(media.publicId, signal)
    signal.throwIfAborted()
    player.open(opened, position, rate ?? 1)
  }
  const play = async () => {
    useRadioStore.getState().stopRadio()
    player.play()
    await player.settle(PATIENCE_MS)
  }

  return {
    kind: 'spoken',
    supportsVolume: true,
    observe,
    holds: itemId => player.holdsItem(itemId),
    setVolume,
    prepare: async (payload, signal) => {
      await open(payload, signal)
      await player.settle(PATIENCE_MS)
    },
    quiesce: async () => {
      player.pause()
      return observe()
    },
    release: async () => {
      player.yield()
      return observe()
    },
    localRecovery: {
      eligible: recoversLocally,
      fence: () => {
        player.stop()
        return observe()
      },
      rearmAfterRegistration: () => undefined,
    },
    execute: async ({ type, payload }, signal) => {
      signal.throwIfAborted()
      switch (type) {
        case 'pause':
        case 'quiesce':
          player.pause()
          break
        case 'stop':
          player.stop()
          break
        case 'volume':
          setVolume(payload.volume ?? 1)
          break
        case 'rate':
          player.setRate(payload.rate ?? 1)
          break
        case 'seek':
          player.seek(payload.position)
          await player.settle(PATIENCE_MS)
          break
        case 'play':
          if (!player.holdsItem(payload.media?.publicId)) await open(payload, signal)
          await play()
          break
        case 'load':
        case 'start':
          await open(payload, signal)
          if (payload.desiredState === 'playing') await play()
          else await player.settle(PATIENCE_MS)
          if (payload.desiredState === 'stopped') player.stop()
          break
        default:
          // The queue of songs waits beside the item, and is kept by the session.
          break
      }

      return observe()
    },
  }
}
