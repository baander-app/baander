import { useQuery } from '@tanstack/react-query'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { VideoPlaybackInformationResourceQualityChoicesItemId } from '@/shared/api-client/gen/endpoints'
import { useImageBlob } from '@/shared/hooks/use-image-blob'

export interface VideoChapter {
  start: number
  end: number
  title: string
}
export interface VideoAudioTrack {
  index: number
  language: string | null
  title: string | null
  codec: string
  channels: number
  isDefault: boolean
}
export interface VideoQualityChoice {
  id: VideoPlaybackInformationResourceQualityChoicesItemId
  label: string
  width: number
  height: number
}
export interface VideoPlaybackInformation {
  qualityChoices: VideoQualityChoice[]
  audioTracks: VideoAudioTrack[]
  subtitleTracks: {
    key: string
    index: number | null
    sourceKind: string
    listingRevision?: string
    fontKeys: string[]
    isSdh: boolean
    language: string | null
    title: string | null
    codec: string
    isDefault: boolean
    isForced: boolean
    isText: boolean
  }[]
  subtitleFonts?: { key: string }[]
  chapters: VideoChapter[]
  preview: {
    state: 'pending' | 'ready' | 'failed' | 'unavailable'
    url: string | null
    interval: number
    width: number
    height: number
    columns: number
    count: number
  }
}

/**
 * The video's playback information and timeline preview. With a party named, the server admits
 * the video as the party's item when the caller's own libraries do not.
 */
export function useVideoPlaybackInformation(videoId: string, party?: string) {
  const query = useQuery({
    queryKey: party === undefined
      ? ['catalog', 'video-playback-information', videoId]
      : ['catalog', 'video-playback-information', videoId, party],
    enabled: videoId.length > 0,
    queryFn: async ({ signal }) =>
      (
        await AXIOS_INSTANCE.get<{ data: VideoPlaybackInformation }>(
          `/api/videos/${encodeURIComponent(videoId)}/playback-information`,
          {
            signal,
            ...(party === undefined ? {} : { params: { party } })
          }
        )
      ).data.data
  })
  const partyQuery = party === undefined ? '' : `?party=${encodeURIComponent(party)}`
  // Only load the authenticated first-party preview endpoint, never a metadata-supplied URL.
  const preview = useImageBlob(
    query.data?.preview.state === 'ready'
      ? `/api/videos/${encodeURIComponent(videoId)}/timeline-preview` + partyQuery
      : null
  )
  return { ...query, previewUrl: preview.src }
}
