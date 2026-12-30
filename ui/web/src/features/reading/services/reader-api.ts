import { isAxiosError } from 'axios'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { IssueDetail, IssueSearch, IssueState, ReadingState } from '../api/types'

export const PAGE_WIDTHS = { small: 240, usual: 1600, large: 2400 } as const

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

export async function searchIssue(issueId: string, query: string, signal: AbortSignal): Promise<IssueSearch> {
  const response = await AXIOS_INSTANCE.get<{ data: IssueSearch }>(
    apiPath`/api/reading/issues/${issueId}/search`,
    { params: { q: query }, signal },
  )

  return response.data.data
}

/** How long a page is asked for again while the server draws it or the pages of other readers before it. */
const ASKING_MS = 60_000

/** @param wantedSince when the page was asked for or came into view, read again after each answer */
export async function fetchPagePicture(
  issueId: string,
  page: number,
  width: PageWidth,
  signal: AbortSignal,
  wantedSince: () => number,
): Promise<Blob> {
  for (;;) {
    try {
      return await requestPagePicture(issueId, page, width, signal)
    } catch (error) {
      const wait = millisecondsUntilDrawn(error)
      if (wait === null || Date.now() + wait >= wantedSince() + ASKING_MS) throw error
      await pause(wait, signal)
    }
  }
}

function pause(milliseconds: number, signal: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    const stop = () => {
      clearTimeout(timer)
      reject(signal.reason as Error)
    }
    const timer = setTimeout(() => {
      signal.removeEventListener('abort', stop)
      resolve()
    }, milliseconds)
    signal.addEventListener('abort', stop, { once: true })
  })
}

/** What the 503 for a page that is still in the queue asks to wait, or null for any other failure. */
function millisecondsUntilDrawn(error: unknown): number | null {
  if (!isAxiosError(error) || error.response?.status !== 503) return null
  const seconds = Number(error.response.headers['retry-after'])

  return seconds > 0 ? seconds * 1000 : null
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
