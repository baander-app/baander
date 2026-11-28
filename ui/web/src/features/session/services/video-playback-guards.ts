import type { PlaybackSnapshotResource, PlaybackViewingContextResource } from '@/shared/api-client/gen/endpoints'
import type { EpisodeAdvanceIntent, VideoEndPauseIntent } from './playback-execution'

interface VideoSource {
  incarnationId: string
  videoId: string
  viewing: PlaybackViewingContextResource | null
  generation: string | null
}

function matchesLocalVideo(
  snapshot: PlaybackSnapshotResource | null,
  localIncarnationId: string | undefined,
  source: VideoSource
): boolean {
  const media = snapshot?.media
  return Boolean(
    snapshot && !snapshot.transfer &&
    snapshot.activeIncarnationId === source.incarnationId && localIncarnationId === source.incarnationId &&
    media?.kind === 'video' && media.publicId === source.videoId &&
    (media.viewing?.titleKind ?? null) === (source.viewing?.titleKind ?? null) &&
    (media.viewing?.titleId ?? null) === (source.viewing?.titleId ?? null) &&
    (snapshot.viewing?.generation ?? null) === source.generation
  )
}

export function matchesVideoEndPause(
  snapshot: PlaybackSnapshotResource | null,
  localIncarnationId: string | undefined,
  intent: VideoEndPauseIntent
): boolean {
  return snapshot?.desiredState === 'playing' && matchesLocalVideo(snapshot, localIncarnationId, intent)
}

export function matchesEpisodeAdvance(
  snapshot: PlaybackSnapshotResource | null,
  localIncarnationId: string | undefined,
  intent: EpisodeAdvanceIntent
): boolean {
  if (!snapshot || snapshot.viewing?.cancelled || snapshot.desiredState === 'stopped') return false
  if (snapshot.desiredState !== (intent.naturalEnd ? 'paused' : 'playing')) return false
  return matchesLocalVideo(snapshot, localIncarnationId, {
    incarnationId: intent.incarnationId,
    videoId: intent.sourceVideoId,
    viewing: { titleKind: 'episode', titleId: intent.sourceEpisodeId },
    generation: intent.sourceGeneration
  })
}

export function isStoppedRemoteForVideoResume(snapshot: PlaybackSnapshotResource, localIncarnationId: string): boolean {
  const remote = snapshot.activeIncarnationId
  return remote !== null && remote !== localIncarnationId && !snapshot.transfer &&
    snapshot.desiredState === 'stopped' && snapshot.observedState === 'stopped' &&
    (snapshot.selectedDestinationId === null || snapshot.selectedDestinationId === snapshot.activeDestinationId)
}
