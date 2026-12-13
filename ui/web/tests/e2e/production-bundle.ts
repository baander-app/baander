import { existsSync, readFileSync } from 'node:fs'
import { isAbsolute, join } from 'node:path'
import type { Browser, BrowserContext, BrowserContextOptions, Page } from '@playwright/test'

/**
 * The output directory of a `vite build` of the web app. When `E2E_PRODUCTION_BUNDLE` names one,
 * the contexts a spec prepares with `serveProductionBundle` run that build in place of the dev
 * server's modules, while the preview still serves the page, the API and the media.
 */
const BUNDLE = process.env.E2E_PRODUCTION_BUNDLE || null

if (BUNDLE !== null && !isAbsolute(BUNDLE)) {
  throw new Error('E2E_PRODUCTION_BUNDLE must be the absolute path of a vite build output directory.')
}

export const PRODUCTION_BUNDLE = BUNDLE !== null

const DEV_CLIENT_MODULE = '/src/shared/api-client/axios-instance.ts'
const BUNDLE_CLIENT_EXPORT = '__baanderE2eHttpClient'
// The app's HTTP client in the minified app chunk: the one axios instance created with the API URL.
const BUNDLE_CLIENT = /([\w$]+)=[\w$.]+\.create\(\{baseURL:window\.__BAANDER_API_URL__\b/g
// What only the dev server serves: source modules, pre-bundled dependencies and its own modules.
const DEV_SERVER_PATH = /^\/(?:src\/|node_modules\/|@)/

interface Entry { css: string[]; js: string[] }

let bundle: { entry: Entry; app: string; appSource: string } | undefined

function readBundle(directory: string) {
  if (bundle) return bundle
  const entry = (JSON.parse(readFileSync(join(directory, '.vite/entrypoints.json'), 'utf8')) as {
    entryPoints: { app: Entry }
  }).entryPoints.app
  const app = entry.js[0]
  if (!app) throw new Error('The production bundle names no app chunk.')
  const source = readFileSync(join(directory, app), 'utf8')
  const clients = [...source.matchAll(BUNDLE_CLIENT)]
  if (clients.length !== 1) {
    throw new Error(`The production bundle's app chunk must create the app's HTTP client once; it does ${clients.length} times.`)
  }
  // An added export reaches the app's own client instance; it changes nothing the app runs.
  bundle = { entry, app, appSource: `${source}\nexport{${clients[0]![1]} as ${BUNDLE_CLIENT_EXPORT}};\n` }
  return bundle
}

interface Served {
  app: boolean
  development: string[]
}

const served = new WeakMap<BrowserContext, Served>()

/**
 * Serves the production bundle to every page of `context`: the dev server's client and React
 * refresh runtime become empty modules, `/src/main.tsx` links the bundle's CSS and imports its app
 * chunk, and `/assets/*` comes from the bundle. Any other dev-server module the page requests
 * throws when it is evaluated and is recorded, so `expectProductionBundle` fails on it. Without
 * `E2E_PRODUCTION_BUNDLE` it does nothing.
 */
export async function serveProductionBundle(context: BrowserContext) {
  if (BUNDLE === null) return
  const directory = BUNDLE
  const { entry, app, appSource } = readBundle(directory)
  const record: Served = { app: false, development: [] }
  served.set(context, record)
  const origin = new URL(process.env.E2E_BASE_URL ?? '').origin
  const javascript = 'text/javascript'
  await context.route(url => url.origin === origin
    && (DEV_SERVER_PATH.test(url.pathname) || url.pathname.startsWith('/assets/')), async (route) => {
    const path = new URL(route.request().url()).pathname
    if (path === '/@vite/client' || path === '/@react-refresh') {
      await route.fulfill({ contentType: javascript, body: 'export default { injectIntoGlobalHook() {} }' })
    } else if (path === '/src/main.tsx') {
      const styles = entry.css.map(href => `{ const link = document.createElement('link'); link.rel = 'stylesheet'; `
        + `link.href = ${JSON.stringify(href)}; document.head.append(link) }`)
      await route.fulfill({ contentType: javascript, body: `${styles.join('\n')}\nimport ${JSON.stringify(app)}\n` })
    } else if (path === app) {
      record.app = true
      await route.fulfill({ contentType: javascript, body: appSource })
    } else if (path.startsWith('/assets/') && existsSync(join(directory, path))) {
      await route.fulfill({ path: join(directory, path) })
    } else if (DEV_SERVER_PATH.test(path)) {
      // A dev-server module would start a second module graph whose auth store never signed in.
      record.development.push(path)
      await route.fulfill({
        contentType: javascript,
        body: `throw new Error(${JSON.stringify(`${path} is a dev-server module; this page runs the production bundle.`)})`,
      })
    } else {
      await route.fallback()
    }
  })
}

/** A new browser context that serves the production bundle when `E2E_PRODUCTION_BUNDLE` is set. */
export async function newAppContext(browser: Browser, options: BrowserContextOptions) {
  const context = await browser.newContext(options)
  await serveProductionBundle(context)
  return context
}

/**
 * In production mode, fails unless `page` loaded the bundle's app chunk and its context loaded no
 * dev-server module.
 */
export async function expectProductionBundle(page: Page) {
  if (BUNDLE === null) return
  const { app } = readBundle(BUNDLE)
  const record = served.get(page.context())
  if (!record) throw new Error('This context does not serve the production bundle.')
  const loaded = await page.evaluate(path => performance.getEntriesByType('resource')
    .some(entry => new URL(entry.name).pathname === path), app)
  if (!record.app || !loaded) throw new Error(`The page did not load the production bundle's app chunk ${app}.`)
  if (record.development.length > 0) {
    throw new Error(`The page loaded dev-server modules beside the production bundle: ${record.development.join(', ')}`)
  }
}

/**
 * Sends a request through the app's own HTTP client, with its DPoP proof and token, and returns
 * the answer's body. The client is the dev server's module, or where the page's context serves
 * the production bundle, the instance its app chunk exports; importing a URL the page has loaded
 * returns the module instance the app runs.
 */
export async function appRequest<T = unknown>(page: Page, method: 'get' | 'put' | 'delete', path: string, body?: unknown): Promise<T> {
  const client = BUNDLE === null || !served.has(page.context())
    ? { module: DEV_CLIENT_MODULE, name: 'AXIOS_INSTANCE' }
    : { module: readBundle(BUNDLE).app, name: BUNDLE_CLIENT_EXPORT }
  return page.evaluate(async ({ client, method, path, body }) => {
    interface Client {
      get(path: string): Promise<{ data: unknown }>
      delete(path: string): Promise<{ data: unknown }>
      put(path: string, body: unknown): Promise<{ data: unknown }>
    }
    const instance = (await import(/* @vite-ignore */ client.module) as Record<string, Client | undefined>)[client.name]
    if (!instance) throw new Error(`${client.module} exports no ${client.name}.`)
    const response = method === 'put' ? await instance.put(path, body) : await instance[method](path)
    return response.data
  }, { client, method, path, body }) as Promise<T>
}
