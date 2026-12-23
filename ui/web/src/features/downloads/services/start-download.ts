import { postDownloadCreate, type DownloadCreateRequest, type DownloadResource } from '@/shared/api-client/gen/endpoints'
import { newRequestId } from './download-bridge'
import { errorStatus } from './server-answer'

/** The request IDs of starts without an answer, by what they ask for. */
const unanswered = new Map<string, string>()

/**
 * Asks the server for a download. A start whose answer was lost repeats its request ID, for which
 * the server answers with the download it may already have made.
 */
export async function startDownload(request: Omit<DownloadCreateRequest, 'requestId'>): Promise<DownloadResource> {
  const content = JSON.stringify(request)
  const requestId = unanswered.get(content) ?? newRequestId()
  unanswered.set(content, requestId)
  try {
    const { data } = await postDownloadCreate({ requestId, ...request })
    unanswered.delete(content)
    return data
  } catch (error) {
    const status = errorStatus(error)
    if (status !== null && status >= 400 && status < 500) unanswered.delete(content)
    throw error
  }
}
