import { isAxiosError } from 'axios'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { IssueDetail, IssueState, ReadingState } from '../api/types'

export const PAGE_WIDTHS = { usual: 1600, large: 2400 } as const

export type PageWidth = (typeof PAGE_WIDTHS)[keyof typeof PAGE_WIDTHS]

export interface PagePosition {
  page: number
  observedAt: string
}

/** The server refused a page because the issue cannot be opened any more. */
export class IssueRefused extends Error {
  readonly reason: IssueState

  constructor(reason: IssueState) {
    super(`The issue is ${reason}.`)
    this.reason = reason
  }
}

export async function fetchIssue(issueId: string, signal: AbortSignal): Promise<IssueDetail> {
  const response = await AXIOS_INSTANCE.get<{ data: IssueDetail }>(apiPath`/api/reading/issues/${issueId}`, { signal })

  return response.data.data
}

export async function fetchPageText(issueId: string, page: number, signal: AbortSignal): Promise<string> {
  const response = await AXIOS_INSTANCE.get<{ data: { text: string } }>(
    apiPath`/api/reading/issues/${issueId}/pages/${page}/text`,
    { signal },
  )

  return response.data.data.text
}

/** How often a page is asked for while the server still draws it; each answer comes after up to 30 seconds. */
const ATTEMPTS_WHILE_DRAWN = 3

export async function fetchPagePicture(
  issueId: string,
  page: number,
  width: PageWidth,
  signal: AbortSignal,
): Promise<Blob> {
  for (let attempt = 1; ; attempt += 1) {
    try {
      return await requestPagePicture(issueId, page, width, signal)
    } catch (error) {
      const wait = secondsUntilDrawn(error)
      if (wait === null || attempt === ATTEMPTS_WHILE_DRAWN) throw error
      await new Promise(resolve => { setTimeout(resolve, wait * 1000) })
      signal.throwIfAborted()
    }
  }
}

/** What the 503 for a page that is still in the queue asks to wait, or null for any other failure. */
function secondsUntilDrawn(error: unknown): number | null {
  if (!isAxiosError(error) || error.response?.status !== 503) return null
  const seconds = Number(error.response.headers['retry-after'])

  return seconds > 0 ? seconds : null
}

async function requestPagePicture(
  issueId: string,
  page: number,
  width: PageWidth,
  signal: AbortSignal,
): Promise<Blob> {
  try {
    const response = await AXIOS_INSTANCE.get<Blob>(
      apiPath`/api/reading/issues/${issueId}/pages/${page}`,
      { params: { width }, responseType: 'blob', signal },
    )

    return response.data
  } catch (error) {
    throw await refusal(error) ?? error
  }
}

/** A picture's request reads every answer as a blob, a refusal's JSON too. */
async function refusal(error: unknown): Promise<IssueRefused | null> {
  if (!isAxiosError(error) || error.response?.status !== 409) return null
  const body: unknown = error.response.data
  if (!(body instanceof Blob)) return null
  const { error: refused } = JSON.parse(await body.text()) as { error?: { details?: { reason?: IssueState } } }
  const reason = refused?.details?.reason

  return reason ? new IssueRefused(reason) : null
}

export const positionPath = (issueId: string) => apiPath`/api/reading/issues/${issueId}/position`

export async function putPosition(issueId: string, position: PagePosition): Promise<ReadingState> {
  const response = await AXIOS_INSTANCE.put<{ data: ReadingState }>(positionPath(issueId), position)

  return response.data.data
}
