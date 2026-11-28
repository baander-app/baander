import { useQuery } from '@tanstack/react-query'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'

export interface VideoIntroSegment {
  episodePublicId: string
  type: 'intro'
  start: number
  end: number
}

export function useVideoIntroSegments(videoId: string, episodeId?: string) {
  return useQuery({
    queryKey: ['catalog', 'video-intro-segments', episodeId, videoId],
    enabled: Boolean(videoId && episodeId),
    queryFn: async ({ signal }) => (
      await AXIOS_INSTANCE.get<{ data: { segments: VideoIntroSegment[] } }>(
        `/api/tv/episodes/${encodeURIComponent(episodeId!)}/videos/${encodeURIComponent(videoId)}/intro-segments`,
        { signal }
      )
    ).data.data.segments
  })
}

export function activeIntroSegment(
  segments: VideoIntroSegment[] | undefined,
  position: number,
  duration: number
) {
  return segments?.find(segment =>
    segment.type === 'intro' &&
    Number.isFinite(segment.start) &&
    Number.isFinite(segment.end) &&
    segment.start >= 0 &&
    segment.end > segment.start &&
    Number.isFinite(position) &&
    Number.isFinite(duration) &&
    duration > 0 &&
    segment.end <= duration &&
    position >= segment.start &&
    position < segment.end
  )
}
