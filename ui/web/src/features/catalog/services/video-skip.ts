import { useVideoPresentation, type VideoPresentation } from '@/features/catalog/stores/video-presentation-store'
import { PlaybackIntentRefused, requestPlayback, type PlaybackIntent } from '@/features/session/services/playback-execution'

/** Where the viewer sees the video of this tab stand: at the target of a skip that is under way. */
export function shownVideoPosition({ waiting, pendingSeekPosition, currentTime }: Pick<VideoPresentation, 'waiting' | 'pendingSeekPosition' | 'currentTime'>): number {
  return waiting?.target ?? pendingSeekPosition ?? currentTime
}

/**
 * Skips the video this tab plays. The skip shows at once; its control reaches the player only
 * after the session's answer. An intent refused before it was sent reaches no player, so its wait
 * ends here.
 */
export async function skipVideo(target: number, intent: PlaybackIntent = { action: 'seek', position: target }): Promise<void> {
  useVideoPresentation.getState().beginWaiting('skip', target)
  const wait = useVideoPresentation.getState().waiting?.startedAt
  try {
    await requestPlayback(intent)
  } catch (reason) {
    if (!(reason instanceof PlaybackIntentRefused)) throw reason
    if (wait !== undefined) useVideoPresentation.getState().abandonWaiting(wait)
  }
}
