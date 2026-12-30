import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { ListeningPositions, ListeningState } from './listening-positions'
import { defaultListeningSpeed } from './audiobook-positions'

interface EpisodeAnswer {
  data: { show: { publicId: string }; listening: ListeningState }
}

const reportPath = (episodeId: string) => apiPath`/api/podcasts/episodes/${episodeId}/position`

async function episode(episodeId: string) {
  const { data } = await AXIOS_INSTANCE.get<EpisodeAnswer>(apiPath`/api/podcasts/episodes/${episodeId}`)

  return data.data
}

/** What the server keeps of a member's podcast episodes. The speed is that of the show. */
export const episodePositions: ListeningPositions = {
  state: async episodeId => (await episode(episodeId)).listening,
  defaultSpeed: defaultListeningSpeed,
  report: (episodeId, report) => AXIOS_INSTANCE.put(reportPath(episodeId), report),
  reportPath,
  saveSpeed: async (episodeId, speed) => {
    const { show } = await episode(episodeId)

    return AXIOS_INSTANCE.put(apiPath`/api/podcasts/shows/${show.publicId}/speed`, { speed })
  },
}
