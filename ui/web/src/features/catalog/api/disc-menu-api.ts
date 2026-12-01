import { isAxiosError } from 'axios'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { apiPath } from '@/shared/api-client/api-path'

export type DiscMenuStatus = 'preparing' | 'menu' | 'content' | 'failed' | 'closed'

export type DiscMenuPresentationMode = 'once' | 'loop' | 'still'

export interface DiscMenuPresentation {
  sequence: number
  mode: DiscMenuPresentationMode
  aspect: '4:3' | '16:9'
  width: number
  height: number
  ready: boolean
}

/** A highlight button in coded frame coordinates; both corners are inclusive. */
export interface DiscMenuButton {
  number: number
  x1: number
  y1: number
  x2: number
  y2: number
}

export interface DiscMenuOverlay {
  revision: number
  presentation: number
  button: number
  buttons: DiscMenuButton[]
}

export interface DiscMenuTitle {
  videoPublicId: string
  chapter: number
  startSeconds: number
  audioLanguage: string | null
  subtitleLanguage: string | null
}

export interface DiscMenuSession {
  id: string
  status: DiscMenuStatus
  revision: number
  presentations: DiscMenuPresentation[]
  overlay: DiscMenuOverlay | null
  title: DiscMenuTitle | null
  error: string | null
}

export type DiscMenuKey = 'up' | 'down' | 'left' | 'right' | 'enter'

export type DiscMenuInput =
  | { kind: 'key'; key: DiscMenuKey }
  | { kind: 'pointer'; x: number; y: number }
  | { kind: 'activate'; x: number; y: number }
  | { kind: 'menu'; menu: 'root' | 'title' }

interface Envelope<T> {
  data: T
}

export async function createDiscMenu(videoPublicId: string): Promise<DiscMenuSession> {
  const response = await AXIOS_INSTANCE.post<Envelope<DiscMenuSession>>('/api/disc-menus', { videoPublicId })

  return response.data.data
}

export async function readDiscMenu(id: string, signal: AbortSignal): Promise<DiscMenuSession> {
  const path = apiPath`/api/disc-menus/${id}`
  const response = await AXIOS_INSTANCE.get<Envelope<DiscMenuSession>>(path, { signal })

  return response.data.data
}

export async function sendDiscMenuInput(
  id: string,
  input: DiscMenuInput,
  signal: AbortSignal
): Promise<DiscMenuSession> {
  const path = apiPath`/api/disc-menus/${id}/input`
  const response = await AXIOS_INSTANCE.post<Envelope<DiscMenuSession>>(path, input, { signal })

  return response.data.data
}

export async function closeDiscMenu(id: string): Promise<void> {
  await AXIOS_INSTANCE.delete(apiPath`/api/disc-menus/${id}`)
}

export function discMenuPresentationPath(id: string, sequence: number): string {
  return apiPath`/api/disc-menus/${id}/presentations/${sequence}`
}

export function discMenuOverlayPath(id: string, revision: number): string {
  return apiPath`/api/disc-menus/${id}/overlays/${revision}`
}

/** Media elements cannot send the client's credentials, so presentation videos and overlay images arrive as blobs. */
export async function readDiscMenuMedia(path: string, signal: AbortSignal): Promise<Blob> {
  const response = await AXIOS_INSTANCE.get<Blob>(path, { responseType: 'blob', signal })

  return response.data
}

export const DISC_MENU_NOT_FOUND = 'This disc backup could not be found. Return to the movie and try again.'
export const DISC_MENU_UNAVAILABLE = 'The disc menu is not available for this source.'
export const DISC_MENU_BUSY = 'The server has no room to open a disc menu right now. Try again in a few minutes.'
export const DISC_MENU_OPEN_FAILED = 'The disc menu could not be opened. Try again.'

/**
 * The message for a failed session create. The API answers 404 when the source is gone or out of
 * reach, 409 with a message when the source has no usable menu, and 503 when no menu session can
 * start.
 */
export function discMenuOpenErrorMessage(error: unknown): string {
  if (!isAxiosError(error)) {
    return DISC_MENU_OPEN_FAILED
  }

  switch (error.response?.status) {
    case 404:
      return DISC_MENU_NOT_FOUND
    case 409:
      return errorBodyMessage(error.response.data) ?? DISC_MENU_UNAVAILABLE
    case 503:
      return DISC_MENU_BUSY
    default:
      return DISC_MENU_OPEN_FAILED
  }
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

/** The `error.message` of an API error body, when it has one. */
function errorBodyMessage(body: unknown): string | undefined {
  if (!isRecord(body) || !isRecord(body.error)) {
    return undefined
  }

  const { message } = body.error

  return typeof message === 'string' && message !== '' ? message : undefined
}
