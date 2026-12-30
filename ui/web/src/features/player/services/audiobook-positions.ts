import { LISTENING_SPEED_KEY } from '@/features/settings/listening-speed'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { getUserSettingsIndex } from '@/shared/api-client/gen/endpoints'
import type { ListeningPositions, ListeningState } from './listening-positions'

interface AudiobookAnswer {
  data: { listening: ListeningState }
}

const reportPath = (itemId: string) => apiPath`/api/audiobooks/${itemId}/position`

/** What the server keeps of a member's audiobooks. */
export const audiobookPositions: ListeningPositions = {
  state: async (itemId) => {
    const { data } = await AXIOS_INSTANCE.get<AudiobookAnswer>(apiPath`/api/audiobooks/${itemId}`)

    return data.data.listening
  },
  defaultSpeed: async () => {
    const { data } = await getUserSettingsIndex()
    const percent = data?.find(({ key }) => key === LISTENING_SPEED_KEY)?.value

    return typeof percent === 'number' ? percent / 100 : 1
  },
  report: (itemId, report) => AXIOS_INSTANCE.put(reportPath(itemId), report),
  reportPath,
  saveSpeed: (itemId, speed) => AXIOS_INSTANCE.put(apiPath`/api/audiobooks/${itemId}/speed`, { speed }),
}
