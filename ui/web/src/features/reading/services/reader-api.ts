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

export async function fetchPagePicture(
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
  const { reason } = JSON.parse(await body.text()) as { reason?: IssueState }

  return reason ? new IssueRefused(reason) : null
}

export const positionPath = (issueId: string) => apiPath`/api/reading/issues/${issueId}/position`

export async function putPosition(issueId: string, position: PagePosition): Promise<ReadingState> {
  const response = await AXIOS_INSTANCE.put<{ data: ReadingState }>(positionPath(issueId), position)

  return response.data.data
}
