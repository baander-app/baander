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
  /** For a still, how long the disc holds it before it continues by itself; null holds it until input. */
  stillSeconds: number | null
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
  /** The presentation it draws over; 0 is a plane without one, such as a Blu-ray pop-up menu. */
  presentation: number
  button: number
  buttons: DiscMenuButton[]
  /** Image size in coded pixels. */
  width: number
  height: number
  /** A Blu-ray pop-up menu over the playing title, which keeps playing. */
  popup: boolean
  /** The selected button in its activated colours, shown from activation until the next overlay. */
  actionUrl: string | null
}

export interface DiscMenuTitle {
  videoPublicId: string
  /** The disc's title number, named again when the player returns to the menu or the title ends. */
  number: number
  /** Counts the titles the session started; a higher one is a new start. */
  sequence: number
  chapter: number
  startSeconds: number
  /** The disc's logical audio stream, from 0. */
  audioStream: number | null
  audioLanguage: string | null
  /** The disc's logical subpicture stream, from 0; null when subtitles are off. */
  subtitleStream: number | null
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
  | { kind: 'menu'; menu: 'root' | 'title'; title?: number; seconds?: number }
  | { kind: 'ended'; title: number }
  | { kind: 'popup'; title: number; seconds: number }

interface Envelope<T> {
  data: T
}

/** Every request on a session names the playback client that opened it. */
function client(requestId: string): { params: { requestId: string } } {
  return { params: { requestId } }
}

export async function createDiscMenu(videoPublicId: string, requestId: string): Promise<DiscMenuSession> {
  const response = await AXIOS_INSTANCE.post<Envelope<DiscMenuSession>>('/api/disc-menus', { videoPublicId, requestId })

  return response.data.data
}

export async function readDiscMenu(id: string, requestId: string, signal: AbortSignal): Promise<DiscMenuSession> {
  const path = apiPath`/api/disc-menus/${id}`
  const response = await AXIOS_INSTANCE.get<Envelope<DiscMenuSession>>(path, { ...client(requestId), signal })

  return response.data.data
}

export async function sendDiscMenuInput(
  id: string,
  requestId: string,
  input: DiscMenuInput,
  signal: AbortSignal
): Promise<DiscMenuSession> {
  const path = apiPath`/api/disc-menus/${id}/input`
  const response = await AXIOS_INSTANCE.post<Envelope<DiscMenuSession>>(path, input, { ...client(requestId), signal })

  return response.data.data
}

export async function closeDiscMenu(id: string, requestId: string): Promise<void> {
  await AXIOS_INSTANCE.delete(apiPath`/api/disc-menus/${id}`, client(requestId))
}

export function discMenuPresentationPath(id: string, sequence: number): string {
  return apiPath`/api/disc-menus/${id}/presentations/${sequence}`
}

export function discMenuOverlayPath(id: string, revision: number): string {
  return apiPath`/api/disc-menus/${id}/overlays/${revision}`
}

/** Media elements cannot send the client's credentials, so presentation videos and overlay images arrive as blobs. */
export async function readDiscMenuMedia(path: string, requestId: string, signal: AbortSignal): Promise<Blob> {
  const response = await AXIOS_INSTANCE.get<Blob>(path, { ...client(requestId), responseType: 'blob', signal })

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

/** Whether the server answered that the session no longer exists for this player. */
export function discMenuSessionGone(error: unknown): boolean {
  const status = isAxiosError(error) ? error.response?.status : undefined

  return status === 404 || status === 410
}

/** Whether a request failed without an answer or with an answer that may differ on a later try. */
export function discMenuRequestRetriable(error: unknown): boolean {
  if (!isAxiosError(error) || error.response === undefined) {
    return true
  }

  const { status } = error.response

  return status === 408 || status === 429 || status >= 500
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

/**
 * A `disc_menu.state` frame the server pushes on the shared WebSocket for a watched session.
 * Anything else, including a frame for another session, is not one.
 */
export function pushedDiscMenuSession(message: unknown, sessionId: string): DiscMenuSession | null {
  if (!isRecord(message) || message.type !== 'disc_menu.state' || !isRecord(message.data)) {
    return null
  }

  const { data } = message

  return data.id === sessionId && typeof data.revision === 'number' && typeof data.status === 'string'
    ? (data as unknown as DiscMenuSession)
    : null
}

/** Whether a frame refuses this session's watch, which leaves the session to HTTP reads. */
export function refusedDiscMenuWatch(message: unknown, sessionId: string): boolean {
  return isRecord(message) && message.type === 'disc_menu.watch_refused' && message.sessionId === sessionId
}
