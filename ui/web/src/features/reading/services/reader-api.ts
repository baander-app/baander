import { isAxiosError } from 'axios'
import { untilReady } from '@/features/reader/services/until-ready'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { readingIssuePageWords } from '@/shared/api-client/gen/endpoints'
import type { IssueDetail, IssueSearch, IssueState } from '../api/types'
import type { PageWord } from '../components/reader/word-selection'

export const PAGE_WIDTHS = { small: 240, usual: 1600, large: 2400 } as const

export type PageWidth = (typeof PAGE_WIDTHS)[keyof typeof PAGE_WIDTHS]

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

/** @param wantedSince as for `untilReady` */
export function fetchPagePicture(
  issueId: string,
  page: number,
  width: PageWidth,
  signal: AbortSignal,
  wantedSince: () => number,
): Promise<Blob> {
  return untilReady(() => requestPagePicture(issueId, page, width, signal), signal, wantedSince)
}

/** The words of a page with their places. With a `query` its finds are marked. */
export async function fetchPageWords(issueId: string, page: number, query: string, signal: AbortSignal): Promise<PageWord[]> {
  const since = Date.now()
  const params = query === '' ? undefined : { q: query }
  const { data } = await untilReady(() => readingIssuePageWords(issueId, page, params, { signal }), signal, () => since)

  return data.words as unknown as PageWord[]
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
