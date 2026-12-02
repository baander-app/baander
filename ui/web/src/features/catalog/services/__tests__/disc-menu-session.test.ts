import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import MockAdapter from 'axios-mock-adapter'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { DiscMenuSession, DiscMenuTitle } from '../../api/disc-menu-api'
import {
  DISC_MENU_CLOSED,
  DISC_MENU_LOST,
  DiscMenuController,
  type DiscMenuView
} from '../disc-menu-session'

vi.mock('@/features/auth/stores/auth-store', () => ({
  useAuthStore: { getState: () => ({ accessToken: null, refreshToken: null }) }
}))
vi.mock('@/shared/crypto/dpop-store', () => ({
  getDpopKeyPair: () => null,
  getDpopNonce: () => null,
  setDpopNonce: vi.fn()
}))
vi.mock('@/shared/crypto/dpop-proof', () => ({ createDpopProof: vi.fn() }))
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: null }))
vi.mock('@/features/session/services/playback-session-coordinator', () => ({
  getPlaybackClientRequestId: vi.fn()
}))

const PLAYER = '0190a4e2-7c1d-7000-8000-00000000d15c'
const SESSION_PATH = '/api/disc-menus/menu-1'
const INPUT_PATH = '/api/disc-menus/menu-1/input'

const TITLE: DiscMenuTitle = {
  videoPublicId: 'feature-video',
  number: 2,
  sequence: 1,
  chapter: 3,
  startSeconds: 912.5,
  audioStream: 1,
  audioLanguage: 'en',
  subtitleStream: null,
  subtitleLanguage: null
}

function titleSession(changes: Partial<DiscMenuSession> = {}): DiscMenuSession {
  return {
    id: 'menu-1',
    status: 'content',
    revision: 1,
    presentations: [],
    overlay: null,
    title: TITLE,
    error: null,
    ...changes
  }
}

let api: MockAdapter
let server: DiscMenuSession
/** The status the next session reads answer with instead of the session; null answers normally. */
let readFailure: number | null
/** Answers for the next inputs, in order, before inputs are accepted again. */
let inputFailures: number[]
let view: DiscMenuView | null
let controller: DiscMenuController | null

async function wait(milliseconds: number) {
  await vi.advanceTimersByTimeAsync(milliseconds)
}

function sessionReads() {
  return api.history.get.filter(request => request.url === SESSION_PATH).length
}

function sentInputs() {
  return api.history.post
    .filter(request => request.url === INPUT_PATH)
    .map(request => JSON.parse(request.data))
}

function deletes() {
  return api.history.delete.filter(request => request.url === SESSION_PATH).length
}

async function startTitleSession(): Promise<DiscMenuController> {
  server = titleSession()
  const started = new DiscMenuController('disc-video', {
    publish: next => {
      view = next
    },
    onTitle: vi.fn(),
    clientId: () => Promise.resolve(PLAYER),
    push: null
  })
  controller = started
  started.start()
  await wait(0)

  return started
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
  api = new MockAdapter(AXIOS_INSTANCE, { onNoMatch: 'throwException' })
  readFailure = null
  inputFailures = []
  view = null
  controller = null
  api.onPost('/api/disc-menus').reply(() => [201, { data: server }])
  api.onGet(SESSION_PATH).reply(() => (readFailure === null ? [200, { data: server }] : [readFailure, {}]))
  api.onPost(INPUT_PATH).reply(() => {
    const failure = inputFailures.shift()

    return failure === undefined ? [202, { data: server }] : [failure, {}]
  })
  api.onDelete(SESSION_PATH).reply(204)
})

afterEach(() => {
  controller?.close()
  api.restore()
  vi.useRealTimers()
})

describe('DiscMenuController reads', () => {
  it('tries a failed read again at the fast interval and keeps the session through a short outage', async () => {
    await startTitleSession()
    readFailure = 502

    await wait(2_000)

    expect(sessionReads()).toBe(1)

    await wait(250)
    await wait(250)

    expect(sessionReads()).toBe(3)
    expect(view?.failure).toBeNull()

    readFailure = null
    await wait(250)

    expect(sessionReads()).toBe(4)

    await wait(1_999)

    expect(sessionReads()).toBe(4)

    await wait(1)

    expect(sessionReads()).toBe(5)
    expect(view?.failure).toBeNull()
    expect(deletes()).toBe(0)
  })

  it('counts the session lost once no read has succeeded for most of the server silence limit', async () => {
    await startTitleSession()
    readFailure = 502

    await wait(44_999)

    expect(view?.failure).toBeNull()

    await wait(1)

    expect(view?.failure).toBe(DISC_MENU_LOST)
    expect(deletes()).toBe(1)

    const reads = sessionReads()
    await wait(5_000)

    expect(sessionReads()).toBe(reads)
  })

  it.each([404, 410])('ends at once when the server answers %i for the session', async status => {
    const started = await startTitleSession()
    readFailure = status

    await wait(2_000)

    expect(view?.failure).toBe(DISC_MENU_CLOSED)
    expect(started.returnToMenu(30)).toBe(false)
    expect(deletes()).toBe(0)
  })
})

describe('DiscMenuController title end', () => {
  it('sends an end that did not reach the server again after the next read that still shows the title', async () => {
    const started = await startTitleSession()
    inputFailures = [503]

    started.titleEnded()
    await wait(0)

    expect(sentInputs()).toEqual([{ kind: 'ended', title: 2 }])
    expect(view?.notice).toBeNull()

    await wait(2_000)

    expect(sentInputs()).toEqual([
      { kind: 'ended', title: 2 },
      { kind: 'ended', title: 2 }
    ])

    started.titleEnded()
    await wait(2_000)

    expect(sentInputs()).toHaveLength(2)
  })

  it('does not send an end again that the server refused', async () => {
    const started = await startTitleSession()
    inputFailures = [409]

    started.titleEnded()
    await wait(2_000)
    await wait(2_000)

    expect(sentInputs()).toEqual([{ kind: 'ended', title: 2 }])
  })

  it('does not send an end again once the disc has moved on from the title', async () => {
    const started = await startTitleSession()
    inputFailures = [503]

    started.titleEnded()
    await wait(0)
    server = titleSession({ revision: 2, title: { ...TITLE, sequence: 2, number: 3 } })
    await wait(2_000)
    await wait(2_000)

    expect(sentInputs()).toEqual([{ kind: 'ended', title: 2 }])
  })
})

describe('DiscMenuController menu calls', () => {
  it('marks a menu call outstanding until the disc leaves the title', async () => {
    const started = await startTitleSession()

    expect(started.returnToMenu(120)).toBe(true)
    expect(view?.callingMenu).toBe(true)

    await wait(2_000)

    expect(view?.callingMenu).toBe(true)

    server = titleSession({ status: 'menu', revision: 2, title: null })
    await wait(2_000)

    expect(view?.callingMenu).toBe(false)
  })

  it('settles a menu call the disc refuses by starting the title again', async () => {
    const started = await startTitleSession()

    started.returnToMenu(120)
    server = titleSession({ revision: 2, title: { ...TITLE, sequence: 2, startSeconds: 120 } })
    await wait(2_000)

    expect(view?.callingMenu).toBe(false)
  })

  it('settles a menu call that did not reach the disc and says so', async () => {
    const started = await startTitleSession()
    inputFailures = [503]

    started.returnToMenu(120)
    await wait(0)

    expect(view?.callingMenu).toBe(false)
    expect(view?.notice).toBe('That choice did not reach the disc menu. Try again.')
  })
})
