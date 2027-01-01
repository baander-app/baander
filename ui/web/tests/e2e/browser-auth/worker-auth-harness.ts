/**
 * Playwright fixtures for the browser-auth suite: one browser per worker and one page per test
 * whose credentials are set up for the store the test chose (`test.use({ store: 'real' })`).
 * Chromium resolves the three baander.app test hosts to the scripted server on the loopback; WebKit
 * has no such flag and reaches the same server through the loopback names, which are secure
 * contexts, so its key store and service worker work.
 */

import { test as base, expect, type Page } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { buildFixtureBundles, type StoreKind } from './fixture-bundles'
import type { RefreshState } from './refresh-state'
import {
  LOOPBACK_HOSTS,
  NAMED_HOSTS,
  startScriptedServer,
  type AuthCall,
  type Observation,
  type RefreshObservation,
  type ScriptedServer,
  type ServerMode,
} from './scripted-server'

/** A pending logout as the page reads it back from its store. */
export interface PendingLogoutView {
  id: string
  accessToken: string
  refreshToken: string
  attempts: number
}

/** What signing with a stored key gave: the signature checked against the stored public key. */
export interface StoredKeySignature {
  verified: boolean
  extractable: boolean
  jkt: string
  typ: string
  alg: string
}

/** What the page script exposes on `window.fixture`; the real store exposes the session and the pending logouts. */
interface BrowserFixture {
  ready: Promise<void>
  pulls(): number
  token(): string | null
  clear(): void
  configure(token: string, keyId: string): Promise<void>
  login(email: string, password: string): Promise<void>
  logout(): Promise<void>
  pendingLogouts(): Promise<PendingLogoutView[]>
  expirePendingLogouts(): Promise<void>
  signWithPendingKey(): Promise<StoredKeySignature | null>
}

export interface Harness {
  apiOrigin: string
  foreignOrigin: string | null
  /** Every image and stream request the scripted server saw since the test started. */
  observations: Observation[]
  /** Every presentation of a refresh token, with its verdict. */
  refreshes: RefreshObservation[]
  /** Every login and logout call. */
  authCalls: AuthCall[]
  refreshState: RefreshState
  /** Loads `url` as an image in `page` (the test's page by default) and reports how it ended. */
  image(url: string, page?: Page): Promise<'loaded' | 'failed'>
  /** Fake store: gives `page` the pair `token` and `token-refresh`, known to the server, and a worker. */
  configure(page: Page, token: string): Promise<void>
  clear(page: Page): Promise<void>
  token(page: Page): Promise<string | null>
  /** Holds the server's answer to presentations of `token` until the returned function runs. */
  gate(token: string): () => void
  setServerMode(mode: ServerMode): void
  /** Stops the service worker through CDP, as the browser does with an idle worker. */
  stopWorker(page: Page): Promise<void>
  /** How many credential pulls the worker made from `page`. */
  pulls(page: Page): Promise<number>
  /** Real store: starts a sign-in on `page`, and returns as soon as the page has its token. */
  startLogin(page: Page, email: string): Promise<void>
  /** Real store: signs `page` in and waits until its worker serves a protected image. */
  login(page: Page, email: string): Promise<void>
  /** Real store: ends the session as the account page does; resolves once the page is on the login route. */
  logout(page: Page): Promise<void>
  /** Real store: the pending logouts `page` reads from its store, oldest first. */
  pendingLogouts(page: Page): Promise<PendingLogoutView[]>
  /** Real store: marks every pending logout's access token as expired. */
  expirePendingLogouts(page: Page): Promise<void>
  /** Real store: signs a proof with the stored key of the oldest pending logout; null without one. */
  signWithPendingKey(page: Page): Promise<StoredKeySignature | null>
  /** The listener returns to `page`: the visibility trigger of the pending-logout delivery. */
  revisit(page: Page): Promise<void>
  /** Console warnings every page of the test printed, with their `[scope]` prefix. */
  warnings: string[]
  /** A second page of the same origin, booted; on the real store it adopts the stored session. */
  openPage(): Promise<Page>
}

interface TestOptions {
  store: StoreKind
}

interface TestFixtures {
  harness: Harness
}

interface WorkerFixtures {
  localServer: ScriptedServer
}

const READY_PATH = '/api/images/ready'
const FIXTURE_PASSWORD = 'correct-horse-battery-staple'

/* Functions passed to page.evaluate are serialized, so each helper names the fixture itself. */

async function fixtureConfigure(page: Page, token: string, keyId: string): Promise<void> {
  await page.evaluate(async ([token, keyId]) => {
    const fixture = Reflect.get(window, 'fixture') as BrowserFixture
    await fixture.ready
    await fixture.configure(token, keyId)
  }, [token, keyId] as const)
}

async function fixtureReady(page: Page): Promise<void> {
  await page.evaluate(async () => {
    const fixture = Reflect.get(window, 'fixture') as BrowserFixture
    await fixture.ready
  })
}

function fixtureToken(page: Page): Promise<string | null> {
  return page.evaluate(async () => {
    const fixture = Reflect.get(window, 'fixture') as BrowserFixture
    await fixture.ready
    return fixture.token()
  })
}

function fixturePulls(page: Page): Promise<number> {
  return page.evaluate(async () => {
    const fixture = Reflect.get(window, 'fixture') as BrowserFixture
    await fixture.ready
    return fixture.pulls()
  })
}

async function fixtureClear(page: Page): Promise<void> {
  await page.evaluate(async () => {
    const fixture = Reflect.get(window, 'fixture') as BrowserFixture
    await fixture.ready
    fixture.clear()
  })
}

async function fixtureLogin(page: Page, email: string): Promise<void> {
  await page.evaluate(async ([email, password]) => {
    const fixture = Reflect.get(window, 'fixture') as BrowserFixture
    await fixture.ready
    await fixture.login(email, password)
  }, [email, FIXTURE_PASSWORD] as const)
}

async function fixtureStartLogin(page: Page, email: string): Promise<void> {
  await page.evaluate(async ([email, password]) => {
    const fixture = Reflect.get(window, 'fixture') as BrowserFixture
    await fixture.ready
    fixture.login(email, password).catch(error => { console.error('The sign-in failed', error) })
  }, [email, FIXTURE_PASSWORD] as const)
  await expect.poll(() => fixtureToken(page)).not.toBeNull()
}

async function fixtureLogout(page: Page): Promise<void> {
  await page.evaluate(async () => {
    const fixture = Reflect.get(window, 'fixture') as BrowserFixture
    await fixture.ready
    await fixture.logout()
  })
}

function fixturePendingLogouts(page: Page): Promise<PendingLogoutView[]> {
  return page.evaluate(async () => {
    const fixture = Reflect.get(window, 'fixture') as BrowserFixture
    await fixture.ready
    return fixture.pendingLogouts()
  })
}

async function fixtureExpirePendingLogouts(page: Page): Promise<void> {
  await page.evaluate(async () => {
    const fixture = Reflect.get(window, 'fixture') as BrowserFixture
    await fixture.ready
    await fixture.expirePendingLogouts()
  })
}

function fixtureSignWithPendingKey(page: Page): Promise<StoredKeySignature | null> {
  return page.evaluate(async () => {
    const fixture = Reflect.get(window, 'fixture') as BrowserFixture
    await fixture.ready
    return fixture.signWithPendingKey()
  })
}

async function fixtureRevisit(page: Page): Promise<void> {
  await page.evaluate(() => {
    document.dispatchEvent(new Event('visibilitychange'))
  })
}

function serverOrigins(server: ScriptedServer): string[] {
  return [server.webOrigin, server.apiOrigin, server.foreignOrigin].filter((origin): origin is string => origin !== null)
}

/** A real protected fetch is the readiness handshake; no activation or signing sleeps. */
async function waitForSignedFetch(page: Page, apiOrigin: string): Promise<void> {
  await expect.poll(() => page.evaluate(async url => (await fetch(url)).status, apiOrigin + READY_PATH)).toBe(200)
}

async function seedCookies(page: Page, origins: string[]): Promise<void> {
  for (const origin of origins) {
    await page.evaluate(async target => {
      await fetch(target + '/seed-cookie', { credentials: 'include' })
    }, origin)
  }
  const cookies = await page.context().cookies()
  expect(cookies.filter(cookie => cookie.name === 'worker-fixture')).toHaveLength(origins.length)
}

function imageOutcome(page: Page, url: string): Promise<'loaded' | 'failed'> {
  return page.evaluate(target => new Promise<'loaded' | 'failed'>(resolve => {
    const image = new Image()
    image.onload = () => resolve('loaded')
    image.onerror = () => resolve('failed')
    image.src = target
    document.body.append(image)
  }), url)
}

/**
 * `ServiceWorker.enable` reports the registration's versions; `ServiceWorker.stopAllWorkers` stops
 * the running one, and the next `workerVersionUpdated` event confirms it is stopped. The next fetch
 * event starts a fresh worker instance with no credentials.
 */
async function stopServiceWorker(page: Page): Promise<void> {
  const session = await page.context().newCDPSession(page)
  try {
    const stopped = new Promise<void>(resolve => {
      session.on('ServiceWorker.workerVersionUpdated', event => {
        if (event.versions.some(version => version.runningStatus === 'stopped')) resolve()
      })
    })
    await session.send('ServiceWorker.enable')
    await session.send('ServiceWorker.stopAllWorkers')
    await stopped
  } finally {
    await session.detach()
  }
}

export const test = base.extend<TestOptions & TestFixtures, WorkerFixtures>({
  store: ['fake', { option: true }],

  localServer: [async ({ browserName }, provide) => {
    expect(['chromium', 'webkit']).toContain(browserName)
    const directory = mkdtempSync(join(tmpdir(), 'baander-browser-auth-'))
    let server: ScriptedServer | undefined
    try {
      const key = join(directory, 'key.pem')
      const cert = join(directory, 'cert.pem')
      if (browserName === 'chromium') {
        execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', key,
          '-out', cert, '-days', '1', '-subj', '/CN=web.baander.app'], { stdio: 'ignore' })
      }
      server = await startScriptedServer(await buildFixtureBundles(),
        browserName === 'webkit' ? LOOPBACK_HOSTS : NAMED_HOSTS,
        browserName === 'chromium' ? { key: readFileSync(key), cert: readFileSync(cert) } : undefined)
      await provide(server)
    } finally {
      await server?.close()
      rmSync(directory, { recursive: true, force: true })
    }
  }, { scope: 'worker' }],

  browser: [async ({ playwright, browserName }, provide) => {
    const browser = browserName === 'webkit'
      ? await playwright.webkit.launch()
      : await playwright.chromium.launch({
        channel: 'chromium',
        args: [
          '--host-resolver-rules=' + Object.values(NAMED_HOSTS).map(host => `MAP ${host} 127.0.0.1`).join(', ') + ', MAP * ~NOTFOUND',
          '--no-proxy-server',
          '--disable-background-networking',
          '--ignore-certificate-errors',
        ],
      })
    try {
      await provide(browser)
    } finally {
      await browser.close()
    }
  }, { scope: 'worker' }],

  context: async ({ browser, localServer }, provide) => {
    const context = await browser.newContext({ serviceWorkers: 'allow', ignoreHTTPSErrors: true })
    const origins = serverOrigins(localServer)
    await context.route('**/*', route => origins.includes(new URL(route.request().url()).origin)
      ? route.continue()
      : route.abort())
    try {
      await provide(context)
    } finally {
      await context.close()
    }
  },

  harness: async ({ page, context, browserName, localServer, store }, provide) => {
    localServer.reset(store)
    const warnings: string[] = []
    const collectWarnings = (target: Page) => {
      target.on('console', message => {
        if (message.type() === 'warning') warnings.push(message.text())
      })
    }
    collectWarnings(page)

    const configure = async (target: Page, token: string): Promise<void> => {
      if (target.url() === 'about:blank') await target.goto(localServer.webOrigin)
      const keyId = `${token}-key`
      localServer.refreshState.login(token, keyId)
      await fixtureConfigure(target, token, keyId)
      await waitForSignedFetch(target, localServer.apiOrigin)
    }

    await page.goto(localServer.webOrigin)
    if (store === 'fake') {
      await configure(page, 'transport-fixture-token')
    } else {
      await fixtureReady(page)
    }
    // WebKit refuses the cookie a cross-site fetch sets; its scenarios observe no media requests, which the seed is for.
    await seedCookies(page, browserName === 'webkit' ? [localServer.webOrigin] : [localServer.webOrigin, localServer.apiOrigin])
    localServer.observations.length = 0
    localServer.refreshes.length = 0
    localServer.authCalls.length = 0

    await provide({
      apiOrigin: localServer.apiOrigin,
      foreignOrigin: localServer.foreignOrigin,
      observations: localServer.observations,
      refreshes: localServer.refreshes,
      authCalls: localServer.authCalls,
      refreshState: localServer.refreshState,
      image: (url, target = page) => imageOutcome(target, url),
      configure,
      clear: fixtureClear,
      token: fixtureToken,
      gate: token => {
        let release!: () => void
        const wait = new Promise<void>(resolve => { release = resolve })
        localServer.gates.set(token, { wait, release })
        return release
      },
      setServerMode: mode => { localServer.mode = mode },
      stopWorker: stopServiceWorker,
      pulls: fixturePulls,
      startLogin: fixtureStartLogin,
      login: async (target, email) => {
        await fixtureLogin(target, email)
        await waitForSignedFetch(target, localServer.apiOrigin)
      },
      logout: fixtureLogout,
      pendingLogouts: fixturePendingLogouts,
      expirePendingLogouts: fixtureExpirePendingLogouts,
      signWithPendingKey: fixtureSignWithPendingKey,
      revisit: fixtureRevisit,
      warnings,
      openPage: async () => {
        const other = await context.newPage()
        collectWarnings(other)
        await other.goto(localServer.webOrigin)
        await fixtureReady(other)
        return other
      },
    })
  },
})

export { expect }
