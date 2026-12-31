import { AxiosError, AxiosHeaders, type InternalAxiosRequestConfig } from 'axios'
import MockAdapter from 'axios-mock-adapter'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'

export interface AskedOfServer {
  method: string
  path: string
  query: Record<string, string>
  body: unknown
}

/** What the server says instead of an answer. */
export class Refusal {
  readonly status: number
  readonly message: string
  readonly reason: string | undefined
  readonly headers: Record<string, string>

  constructor(status: number, message: string, reason?: string, headers: Record<string, string> = {}) {
    this.status = status
    this.message = message
    this.reason = reason
    this.headers = headers
  }
}

type Answer = (asked: AskedOfServer) => unknown

/** Answers the requests of the client by method and path, and keeps what it was asked. Other requests get a 404. */
export class FakeServer {
  readonly asked: AskedOfServer[] = []
  private readonly adapter = new MockAdapter(AXIOS_INSTANCE)
  private readonly answers: { method: string; path: string | RegExp; answer: Answer }[] = []

  constructor() {
    this.adapter.onAny().reply(async config => {
      const { pathname, searchParams } = new URL(config.url!, 'https://baander.app')
      const asked: AskedOfServer = {
        method: config.method!.toUpperCase(),
        path: decodeURIComponent(pathname),
        query: { ...Object.fromEntries(searchParams), ...config.params as object },
        body: typeof config.data === 'string' ? JSON.parse(config.data) : config.data,
      }
      this.asked.push(asked)
      const known = this.answers.findLast(({ method, path }) => (
        method === asked.method && (typeof path === 'string' ? path === asked.path : path.test(asked.path))
      ))
      const answer = known ? await known.answer(asked) : new Refusal(404, 'Not found')
      if (!(answer instanceof Refusal)) return [answer === undefined ? 204 : 200, answer]

      const { status, message, reason, headers } = answer
      const request = config as InternalAxiosRequestConfig
      throw new AxiosError(message, AxiosError.ERR_BAD_REQUEST, request, null, {
        status,
        statusText: '',
        headers: AxiosHeaders.from(headers),
        config: request,
        data: { error: { code: status, message, details: { reason } } },
      })
    })
  }

  /** The last answer for a path counts. A function is asked at each request, and `undefined` has no content. */
  on(method: 'GET' | 'PUT' | 'POST' | 'PATCH' | 'DELETE', path: string | RegExp, answer: unknown): void {
    this.answers.push({ method, path, answer: typeof answer === 'function' ? answer as Answer : () => answer })
  }

  requests(method: string, path: string | RegExp): AskedOfServer[] {
    return this.asked.filter(asked => (
      asked.method === method && (typeof path === 'string' ? path === asked.path : path.test(asked.path))
    ))
  }

  close(): void {
    this.adapter.restore()
  }
}
