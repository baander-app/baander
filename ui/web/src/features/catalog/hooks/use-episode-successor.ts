import { useQuery } from '@tanstack/react-query'
import { getEpisodeSuccessor, type EpisodeSuccessorResource } from '@/shared/api-client/gen/endpoints'
import type { EpisodeAdvanceOffer } from '../services/episode-countdown'

export function useEpisodeSuccessor(videoId: string, episodeId: string | undefined, enabled: boolean) {
  return useQuery({
    queryKey: ['catalog', 'episode-successor', episodeId, videoId],
    enabled: enabled && Boolean(videoId && episodeId),
    queryFn: async ({ signal }) => (await getEpisodeSuccessor(episodeId!, videoId, { signal })).data
  })
}

export function episodeAutoplayOffer(
  source: EpisodeSuccessorResource | undefined,
  episodeId: string | undefined,
  videoId: string,
  naturalEnd: boolean
): EpisodeAdvanceOffer | null {
  if (!source || source.sourceEpisodeId !== episodeId || source.sourceVideoId !== videoId) return null
  const candidate = naturalEnd ? source.fileEndSuccessor : source.successor
  if (!candidate) return null
  if (!naturalEnd && candidate.videoId === videoId && source.successorStartSeconds === null) return null

  return {
    sourceEpisodeId: source.sourceEpisodeId,
    sourceVideoId: source.sourceVideoId,
    targetEpisodeId: candidate.titleId,
    targetVideoId: candidate.videoId,
    title: candidate.title
  }
}
