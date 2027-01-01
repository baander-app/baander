import { isAxiosError } from 'axios'
import i18n from 'i18next'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { isGone, type ItemResponse } from '@/shared/api-client/answers'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { PodcastEpisodeFileResource } from '@/shared/api-client/gen/endpoints'
import translations from '@/shared/i18n/locales/en/translation.json'

const SAMPLE_MS = 1_000
const SAMPLE_TIMEOUT_MS = 10_000
/** How many samples in a row may stay without an answer, as while the server restarts. */
const MOST_MISSES = 60

const sentences = translations.player.spoken.file.failure

/** The server cannot get the file of an episode. The message says why in the language of the listener. */
export class EpisodeFileError extends Error {}

function because(reason: keyof typeof sentences): EpisodeFileError {
  const fallback = sentences[reason]

  return new EpisodeFileError(i18n.t(`player.spoken.file.failure.${reason}`, { defaultValue: fallback }) || fallback)
}

/** Why a request brought no state of the file. Of the refusals, only the one of too many fetches has words for the listener. */
function explained(error: unknown): EpisodeFileError {
  if (error instanceof EpisodeFileError) return error
  if (isGone(error)) return because('gone')
  const unanswered = because('unanswered')

  return isAxiosError(error) && error.response?.status === 429
    ? new EpisodeFileError(parseApiError(error, unanswered.message).message)
    : unanswered
}

const isMiss = (error: unknown) => isAxiosError(error) && (error.response === undefined || error.response.status >= 500)

/** A file that is here stays as it is, and so does one that is on its way. */
async function ask(episodeId: string, signal: AbortSignal): Promise<PodcastEpisodeFileResource> {
  const { data } = await AXIOS_INSTANCE.post<ItemResponse<PodcastEpisodeFileResource>>(
    apiPath`/api/podcasts/episodes/${episodeId}/file`,
    undefined,
    { signal },
  )

  return data.data
}

async function sample(episodeId: string, signal: AbortSignal): Promise<PodcastEpisodeFileResource> {
  const { data } = await AXIOS_INSTANCE.get<ItemResponse<PodcastEpisodeFileResource>>(
    apiPath`/api/podcasts/episodes/${episodeId}/file`,
    { signal, timeout: SAMPLE_TIMEOUT_MS },
  )

  return data.data
}

async function follow(episodeId: string, signal: AbortSignal, onProgress: (percent: number | null) => void): Promise<void> {
  let file = await ask(episodeId, signal)
  let misses = 0
  while (file.state !== 'kept') {
    signal.throwIfAborted()
    if (file.state === 'failed') throw because(file.failure ?? 'no_answer')
    onProgress(file.percent)
    await new Promise((resolve) => { setTimeout(resolve, SAMPLE_MS) })
    signal.throwIfAborted()
    // The server forgot the request when it let go of the file again.
    const read = file.state === 'none' ? ask : sample
    try {
      file = await read(episodeId, signal)
      misses = 0
    } catch (error) {
      misses += 1
      if (!isMiss(error) || misses > MOST_MISSES) throw error
    }
  }
}

/**
 * Has the server get the file of an episode, and resolves once it is here. `onProgress` hears about
 * once a second how far it is, and never of a file that was here already.
 */
export async function awaitEpisodeFile(
  episodeId: string,
  signal: AbortSignal,
  onProgress: (percent: number | null) => void,
): Promise<void> {
  try {
    await follow(episodeId, signal, onProgress)
  } catch (error) {
    signal.throwIfAborted()
    throw explained(error)
  }
  signal.throwIfAborted()
}
