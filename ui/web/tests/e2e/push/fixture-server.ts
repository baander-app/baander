import { createReadStream } from 'node:fs'
import type { IncomingMessage, ServerResponse } from 'node:http'
import { fileURLToPath } from 'node:url'
import type { Plugin } from 'vite'
import { bundleServiceWorker } from '../helpers/service-worker'
import { FIXTURE_ACCOUNTS, initialState, type FixtureState } from './fixture-state'
import { PUSH_STAND_IN, WORKER_STAND_IN } from './stand-in'

const folder = (path: string) => fileURLToPath(new URL(path, import.meta.url))

async function bodyOf(request: IncomingMessage): Promise<Record<string, unknown>> {
  let body = ''
  for await (const chunk of request) body += String(chunk)

  return body === '' ? {} : JSON.parse(body) as Record<string, unknown>
}

function answer(response: ServerResponse, status: number, body?: unknown) {
  response.writeHead(status, { 'Content-Type': 'application/json' })
  response.end(body === undefined ? undefined : JSON.stringify(body))
}

const refusal = (code: number, message: string) => ({ error: { message, code } })

/** The access token names its account, so that the server knows who asks. */
function accountOf(request: IncomingMessage): string | null {
  return /^DPoP (\w+)\.\d+$/.exec(request.headers.authorization ?? '')?.[1] ?? null
}

/** What the application asks for at its start, and the routes of push messages and of notifications. */
export function fixtureServer(): Plugin {
  let state: FixtureState = initialState()
  let signIns = 0

  async function serveApi(path: string, request: IncomingMessage, response: ServerResponse) {
    const route = `${request.method} ${path}`
    const account = accountOf(request)
    if (route === 'POST /api/auth/login') {
      const { email } = await bodyOf(request) as { email: string }
      const user = FIXTURE_ACCOUNTS.find(one => one.email === email)
      if (!user) return answer(response, 401, refusal(401, 'Unknown account'))
      const token = `${user.publicId}.${++signIns}`
      return answer(response, 200, { data: { accessToken: token, refreshToken: `${token}-refresh`, tokenType: 'DPoP', expiresIn: 3600, user } })
    }
    if (route === 'POST /api/auth/logout') {
      state.logouts++
      return answer(response, 200, { data: {} })
    }
    const user = FIXTURE_ACCOUNTS.find(({ publicId }) => publicId === account)
    if (!user) return answer(response, 401, refusal(401, 'Sign in first'))
    if (route === 'GET /api/auth/me') return answer(response, 200, { data: user })
    if (route === 'GET /api/live/recovery') {
      return answer(response, 200, {
        version: 1,
        families: ['notifications'],
        authorizationFingerprint: 'a'.repeat(16),
        health: { state: 'current', oldestPendingAgeMs: null },
      })
    }
    if (route === 'GET /api/push/key') return answer(response, 200, { data: { publicKey: state.publicKey } })
    if (route === 'POST /api/push/subscribe') {
      const { endpoint } = await bodyOf(request) as { endpoint: string }
      const status = state.refusals.shift()
      if (status !== undefined) return answer(response, status, refusal(status, 'Refused'))
      state.registrations.push({ account: user.publicId, endpoint })
      return answer(response, 201, { status: 'subscribed' })
    }
    if (route === 'DELETE /api/push/subscribe') {
      const { endpoint } = await bodyOf(request) as { endpoint: string }
      state.removals.push(endpoint)
      return answer(response, 204)
    }
    if (route === 'GET /api/notifications/preferences/') return answer(response, 200, { data: state.choices })
    if (route === 'PUT /api/notifications/preferences/') {
      const { preferences } = await bodyOf(request) as { preferences: Pick<FixtureState['choices'][number], 'category' | 'channel' | 'enabled'>[] }
      state.choices = state.choices.map(choice => ({
        ...choice,
        ...preferences.find(({ category, channel }) => category === choice.category && channel === choice.channel),
      }))
      return answer(response, 200, { data: { updated: true } })
    }
    if (route === 'GET /api/notifications/') return answer(response, 200, { data: state.notifications, nextCursor: null })
    if (route === 'GET /api/notifications/unread-count') {
      return answer(response, 200, { data: { count: state.notifications.filter(({ isRead }) => !isRead).length } })
    }
    const [, opened] = /^PATCH \/api\/notifications\/([\w-]+)\/read$/.exec(route) ?? []
    if (opened !== undefined) {
      const message = state.notifications.find(({ publicId }) => publicId === opened)
      if (!message) return answer(response, 404, refusal(404, 'Not found'))
      message.isRead = true
      return answer(response, 200, { data: message })
    }

    return answer(response, 404, refusal(404, 'Not in this fixture'))
  }

  async function serveFixture(path: string, request: IncomingMessage, response: ServerResponse) {
    if (path === '/fixture/reset') {
      state = initialState()
      return answer(response, 204)
    }
    if (path === '/fixture/state' && request.method === 'POST') Object.assign(state, await bodyOf(request))
    if (path === '/fixture/windows' && request.method === 'POST') {
      state.windows.push(await bodyOf(request) as unknown as FixtureState['windows'][number])
    }
    if (path === '/fixture/shown' && request.method === 'POST') {
      state.shown.push(await bodyOf(request) as unknown as FixtureState['shown'][number])
    }
    if (path === '/fixture/silent') {
      response.writeHead(200, { 'Content-Type': 'text/html' })
      return response.end('<!doctype html><title>A page that knows nothing of messages</title>')
    }

    return answer(response, 200, state)
  }

  return {
    name: 'push-fixture',
    async configureServer(server) {
      // The stand-ins take the place of what would reach a push service or the desktop.
      const worker = [PUSH_STAND_IN, WORKER_STAND_IN, await bundleServiceWorker()].join('\n')
      server.middlewares.use((request, response, next) => {
        const path = new URL(request.url ?? '/', 'http://localhost').pathname
        const fail = (error: unknown) => {
          server.config.logger.error(String(error))
          answer(response, 500, refusal(500, String(error)))
        }
        if (path === '/auth-stream-worker.js') {
          response.writeHead(200, { 'Content-Type': 'text/javascript', 'Cache-Control': 'no-cache' })
          response.end(worker)
        } else if (path.startsWith('/icons/')) {
          response.writeHead(200, { 'Content-Type': 'image/png' })
          createReadStream(folder(`../../../../../public${path}`)).on('error', fail).pipe(response)
        } else if (path.startsWith('/fixture/')) {
          serveFixture(path, request, response).catch(fail)
        } else if (path.startsWith('/api/')) {
          serveApi(path, request, response).catch(fail)
        } else {
          next()
        }
      })
    },
  }
}
