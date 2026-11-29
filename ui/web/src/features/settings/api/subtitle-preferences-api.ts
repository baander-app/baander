import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'

import type {
  GetSubtitlePreferencesReadParams,
  SubtitleSelectionResource,
} from '@/shared/api-client/gen/endpoints'

export type SubtitleChoice = NonNullable<SubtitleSelectionResource['choice']>
export type SubtitleSelection = SubtitleSelectionResource
export type SubtitlePreferenceSource = GetSubtitlePreferencesReadParams

interface SubtitleSelectionResponse {
  data: SubtitleSelection
}

export async function readSubtitlePreferences(source: SubtitlePreferenceSource, signal?: AbortSignal): Promise<SubtitleSelection> {
  const response = await AXIOS_INSTANCE<SubtitleSelectionResponse>({
    url: '/api/user/subtitle-preferences',
    method: 'GET',
    params: source,
    signal,
  })
  return response.data.data
}

export async function saveSeriesSubtitlePreference(
  source: Required<SubtitlePreferenceSource>,
  trackKey: string | null,
  expectedVersion: number,
  signal?: AbortSignal,
): Promise<SubtitleSelection> {
  const response = await AXIOS_INSTANCE<SubtitleSelectionResponse>({
    url: '/api/user/subtitle-preferences/series',
    method: 'PUT',
    params: source,
    data: { trackKey, expectedVersion },
    signal,
  })
  return response.data.data
}

export async function resetSeriesSubtitlePreference(
  source: Required<SubtitlePreferenceSource>,
  expectedVersion: number,
  signal?: AbortSignal,
): Promise<SubtitleSelection> {
  const response = await AXIOS_INSTANCE<SubtitleSelectionResponse>({
    url: '/api/user/subtitle-preferences/series',
    method: 'DELETE',
    params: source,
    data: { expectedVersion },
    signal,
  })
  return response.data.data
}
