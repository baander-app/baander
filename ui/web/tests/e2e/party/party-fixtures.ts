import { writeFile } from 'node:fs/promises'
import { connect, createServer, type AddressInfo, type Server, type Socket } from 'node:net'
import {
  expect,
  type Browser,
  type BrowserContext,
  type BrowserType,
  type Locator,
  type Page,
  type TestInfo,
} from '@playwright/test'
import {
  FixtureClient,
  login,
  type FixtureManifest,
  type FixtureReceipt,
  type FixtureResponse,
  type FixtureUser,
  type PartyMediaReceipt,
  type PartyMemberReport,
  type PartyPeopleReceipt,
  type PartyPerson,
  type PartyReportsReceipt,
} from '../live-updates/capacity-fixtures'

/** The sync bound: a following member stays this close to the party's position. */
export const SYNC_BOUND_SECONDS = 0.5
/** How soon a member comes back within the bound after a join, a seek or a stall. */
export const RECONVERGENCE_LIMIT_MS = 5_000
/** A member's lease runs this long from the arrival of their last report. */
const LEASE_MS = 60_000
/**
 * How far a member's reported drift may sit from the server's arrival-time measure, as a median
 * over a window: the member's clock error plus the usual delivery time of a report.
 */
export const CLOCK_GAP_LIMIT_SECONDS = 0.1

/**
 * Launches the browser muted, so no party check is audible: Chromium through `--mute-audio`,
 * Firefox through a zero output volume scale.
 */
export async function launchMutedBrowser(browserType: BrowserType, headless: boolean): Promise<Browser> {
  return browserType.name() === 'firefox'
    ? browserType.launch({ headless, firefoxUserPrefs: { 'media.volume_scale': '0.0' } })
    : browserType.launch({ headless, args: ['--mute-audio'] })
}

/** A signed-in member's browser: their own context and page. */
export interface PartyBrowser {
  name: string
  user: FixtureUser & { name: string }
  context: BrowserContext
  page: Page
  /** The page's party and media exchanges and its console errors, kept in the test's output. */
  trace: string[]
}

/**
 * Records the page's party, video, stream and guest setup exchanges, with the answers to refusals
 * and stream decisions, and its console errors.
 */
function traceExchanges(page: Page): string[] {
  const trace: string[] = []
  const started = Date.now()
  page.on('console', message => {
    if (message.type() === 'error') trace.push(`${Date.now() - started} console: ${message.text().slice(0, 300)}`)
  })
  page.on('response', async response => {
    const url = new URL(response.url())
    if (!/^\/api\/(party|videos|stream|auth\/guest-setup)\//.test(url.pathname)) return
    const decision = url.pathname === '/api/stream/delivery' || response.status() >= 400
    const body = decision ? (await response.text().catch(() => '')).slice(0, 300) : ''
    trace.push(`${Date.now() - started} ${response.request().method()} ${response.status()} ${url.pathname} ${body}`)
  })
  return trace
}

export interface PartyRunOptions {
  /** Display names for the run's users, from the first; each gets the run's suffix. */
  people: { name: string; mayHost?: boolean }[]
  /** Generated media for watch parties; none for a jam. */
  media?: { movieSeconds?: number; episodeSeconds?: number[]; codec?: 'h264' | 'mpeg4'; access?: number[] }
  /** Songs added to the run's album after its first, for jams. */
  songs?: { count: number; seconds: number }
  /** With it the observer holds ROLE_SUPER_ADMIN. */
  superAdmin?: boolean
}

/**
 * One party check's fixture run and muted browser: named people, generated media, one browser
 * context per member, and the cleanup that leaves every page through `about:blank` first, so its
 * close report retires the page's playback registration.
 */
export class PartyRun {
  readonly browsers: PartyBrowser[] = []
  private readonly links: ThrottledLink[] = []
  people: PartyPerson[] = []
  media: PartyMediaReceipt | null = null
  songs: { id: string; publicId: string }[] = []
  /** The album that holds the run's songs. */
  album: { id: string; publicId: string } | null = null
  private queue: Promise<unknown> = Promise.resolve()

  readonly fixture: FixtureClient
  readonly browser: Browser
  readonly baseURL: string
  readonly manifest: FixtureManifest

  private constructor(fixture: FixtureClient, browser: Browser, baseURL: string, manifest: FixtureManifest) {
    this.fixture = fixture
    this.browser = browser
    this.baseURL = baseURL
    this.manifest = manifest
  }

  static async start(
    browserType: BrowserType,
    headless: boolean,
    baseURL: string | undefined,
    options: PartyRunOptions,
  ): Promise<PartyRun> {
    if (!baseURL) throw new Error('An explicit isolated preview URL is required.')
    const fixture = FixtureClient.start()
    let browser: Browser | null = null
    try {
      const manifest = (await fixture.request<FixtureManifest>({ op: 'create', superAdmin: options.superAdmin === true })).receipt
      browser = await launchMutedBrowser(browserType, headless)
      const run = new PartyRun(fixture, browser, baseURL, manifest)
      run.people = (await fixture.request<PartyPeopleReceipt>({
        op: 'party-people',
        people: options.people.map((person, index) => ({ index, ...person })),
      })).receipt.people
      if (options.media) {
        run.media = (await fixture.request<PartyMediaReceipt>({ op: 'party-media', ...options.media })).receipt
      }
      if (options.songs) {
        const catalog = await fixture.request<{ createdSongs: { id: string; publicId: string }[]; album: { id: string; publicId: string } }>({
          op: 'catalog', albums: 1, songs: options.songs.count + 1, durations: [options.songs.seconds],
        })
        run.songs = catalog.receipt.createdSongs
        run.album = catalog.receipt.album
      }
      return run
    } catch (error) {
      await browser?.close().catch(() => undefined)
      await cleanupFixture(fixture)
      throw error
    }
  }

  get run(): string {
    return this.fixture.run
  }

  /**
   * Sends a fixture command after the ones before it: the executor serves one at a time, and its
   * lifecycle lock refuses a second executor for the same preview.
   */
  request<T = FixtureReceipt>(command: { op: string; [key: string]: unknown }): Promise<FixtureResponse<T>> {
    const next = this.queue.then(() => this.fixture.request<T>(command))
    this.queue = next.catch(() => undefined)
    return next
  }

  /** The run user with the person's index, under their party name. */
  person(index: number): FixtureUser & { name: string } {
    const person = this.people.find(entry => entry.index === index)
    if (!person) throw new Error(`Person ${index} has no party name.`)
    return { ...this.manifest.users[index]!, name: person.name }
  }

  /**
   * Opens a context for the user, names its device and signs in through the login page. A link
   * carries the context's traffic; the preparation runs on the page before it loads anything, for
   * routes that must see its first socket.
   */
  async open(
    user: FixtureUser & { name: string },
    options: { device?: string; link?: ThrottledLink; prepare?: (page: Page) => Promise<void> } = {},
  ): Promise<PartyBrowser> {
    const device = options.device ?? user.name
    const context = await this.browser.newContext({
      baseURL: this.baseURL,
      ignoreHTTPSErrors: true,
      viewport: { width: 1280, height: 800 },
      ...(options.link ? { proxy: options.link.proxy } : {}),
    })
    await context.addInitScript((deviceName: string) => {
      localStorage.setItem('baander-device-name', deviceName)
    }, device)
    const page = await context.newPage()
    const member = { name: device, user, context, page, trace: traceExchanges(page) }
    this.browsers.push(member)
    await options.prepare?.(page)
    await signIn(page, user)
    return member
  }

  /** A network link for a member's browser context, closed with the run. */
  async link(): Promise<ThrottledLink> {
    const link = await ThrottledLink.start()
    this.links.push(link)
    return link
  }

  /** Changes party settings for the run; cleanup puts the server's own values back. */
  async settings(settings: Record<string, boolean | number>): Promise<void> {
    await this.request({ op: 'party-settings', settings })
  }

  /** A context that is not signed in, for a page opened from a link. */
  async openSignedOut(name: string): Promise<{ context: BrowserContext; page: Page }> {
    const context = await this.browser.newContext({
      baseURL: this.baseURL,
      ignoreHTTPSErrors: true,
      viewport: { width: 1280, height: 800 },
    })
    const page = await context.newPage()
    this.browsers.push({ name, user: { ...this.manifest.observer, name }, context, page, trace: traceExchanges(page) })
    return { context, page }
  }

  async close(testInfo: TestInfo): Promise<void> {
    const failures: unknown[] = []
    await testInfo.attach('fixture-receipts', {
      body: JSON.stringify(this.fixture.receipts.slice(-200), null, 2),
      contentType: 'application/json',
    }).catch(error => failures.push(error))
    for (const member of this.browsers) {
      for (const page of member.context.pages()) {
        await attachPage(testInfo, member.name, page, member.trace).catch(() => undefined)
        await page.goto('about:blank', { timeout: 5_000 }).catch(() => undefined)
      }
    }
    for (const member of this.browsers) {
      await member.context.close().catch(error => failures.push(error))
    }
    await this.browser.close().catch(error => failures.push(error))
    for (const link of this.links) await link.close().catch(error => failures.push(error))
    await this.queue
    await cleanupFixture(this.fixture).catch(error => failures.push(error))
    if (failures.length > 0) {
      throw new AggregateError(failures, 'Closing the party run failed.')
    }
  }
}

/**
 * Signs in through the login page. On a loaded preview host a fresh context's first, uncached load
 * of the dev server's modules can outlast the login helper's waits, and now and then the page stays
 * blank; the sign-in then starts over from a new page load, at most three times.
 */
async function signIn(page: Page, user: FixtureUser): Promise<void> {
  for (let attempt = 1; ; attempt += 1) {
    try {
      await page.goto('/login')
      await page.getByLabel(/email/i).waitFor({ timeout: 30_000 })
      await login(page, user)
      return
    } catch (error) {
      if (attempt === 3 || !(error instanceof Error) || error.name !== 'TimeoutError') throw error
    }
  }
}

/** Keeps what a member's page showed at the end, before cleanup leaves it, in the test's output. */
async function attachPage(testInfo: TestInfo, name: string, page: Page, trace: string[]): Promise<void> {
  const file = name.replace(/[^a-z0-9]+/gi, '-').toLowerCase()
  const screenshot = testInfo.outputPath(`${file}-page.png`)
  await page.screenshot({ path: screenshot, timeout: 5_000 })
  await testInfo.attach(`${name} page`, { path: screenshot, contentType: 'image/png' })
  const outline = testInfo.outputPath(`${file}-page.txt`)
  await writeFile(outline, `${page.url()}\n${await page.locator('body').ariaSnapshot({ timeout: 5_000 })}`)
  await testInfo.attach(`${name} page outline`, { path: outline, contentType: 'text/plain' })
  const exchanges = testInfo.outputPath(`${file}-exchanges.txt`)
  await writeFile(exchanges, trace.join('\n'))
  await testInfo.attach(`${name} exchanges`, { path: exchanges, contentType: 'text/plain' })
}

async function cleanupFixture(fixture: FixtureClient): Promise<void> {
  try {
    if (fixture.run) expect((await fixture.request({ op: 'cleanup' })).receipt.complete).toBe(true)
  } finally {
    await fixture.close()
  }
}

/** Sends a request through the SPA's own authenticated client, as the signed-in member. */
export async function partyRequest<T = unknown>(
  page: Page,
  method: 'get' | 'post' | 'put' | 'patch' | 'delete',
  path: string,
  body?: unknown,
): Promise<T> {
  return page.evaluate(async ({ method, path, body }) => {
    const modulePath = '/src/shared/api-client/axios-instance.ts'
    const { AXIOS_INSTANCE } = await import(/* @vite-ignore */ modulePath) as {
      AXIOS_INSTANCE: { request: (config: { method: string; url: string; data?: unknown }) => Promise<{ data: unknown }> }
    }
    return (await AXIOS_INSTANCE.request({ method, url: path, data: body })).data
  }, { method, path, body }) as Promise<T>
}

/** The party's public ID from the party route the page shows. */
export function partyIdFrom(page: Page): string {
  const match = /\/party\/([^/?#]+)/.exec(new URL(page.url()).pathname)
  if (!match) throw new Error(`The page shows no party: ${page.url()}`)
  return decodeURIComponent(match[1]!)
}

/** The context panel's party tab, or the party sheet at narrow widths. */
export function partyPanel(page: Page): Locator {
  return page.getByRole('tabpanel', { name: 'Party' })
}

/** The member row of the person in the party panel. */
export function memberRow(page: Page, name: string): Locator {
  return partyPanel(page).getByRole('region', { name: 'People' }).getByRole('listitem').filter({ hasText: name })
}

/** Starts a watch party from the movie's detail page menu, as a host does. */
export async function startWatchPartyFromMovie(page: Page, movie: { publicId: string; title: string }): Promise<string> {
  await page.goto(`/movies/${movie.publicId}`)
  await page.getByRole('button', { name: `Options for ${movie.title}`, exact: true }).click()
  await page.getByRole('menuitem', { name: 'Start a watch party', exact: true }).click()
  await expect(page).toHaveURL(/\/party\/[^/]+$/)
  await expect(page.getByRole('region', { name: 'Party video' })).toBeVisible()
  return partyIdFrom(page)
}

/** Invites the person by name through the panel's search, as the host. */
export async function inviteByName(host: Page, name: string): Promise<void> {
  const invite = partyPanel(host).getByRole('region', { name: 'Invite' })
  await invite.getByRole('searchbox', { name: 'Find people by name' }).fill(name)
  const row = invite.getByRole('listitem').filter({ hasText: name })
  await row.getByRole('button', { name: 'Invite', exact: true }).click()
  await expect(row.getByRole('button', { name: 'Invited', exact: true })).toBeVisible()
}

/**
 * Opens the path inside the running app, as a link the app shows does. The link test in
 * `refusals.spec.ts` opens a party link with a page load of its own, as a link from a chat opens.
 */
export async function openInApp(page: Page, path: string): Promise<void> {
  await page.evaluate((href) => {
    history.pushState(null, '', href)
    dispatchEvent(new PopStateEvent('popstate', { state: null }))
  }, path)
  await expect(page).toHaveURL(url => url.pathname === path)
}

/** The party's link as the app opens it. */
export function partyPath(partyId: string): string {
  return `/party/${encodeURIComponent(partyId)}`
}

/** Opens the party link and joins with the invitation; the tap also lets the page play. */
export async function joinFromLink(page: Page, partyId: string): Promise<void> {
  await openInApp(page, partyPath(partyId))
  await expect(page.getByText('You are invited. Join to play along from where the party is now.')).toBeVisible()
  await page.getByRole('button', { name: 'Join', exact: true }).click()
}

/** The host's ready check: starts the party's first item. */
export async function startPlayback(host: Page): Promise<void> {
  const start = partyPanel(host).getByRole('region', { name: 'Ready check' }).getByRole('button', { name: 'Start', exact: true })
  await expect(start, 'the host\'s device loaded the first item').toBeEnabled({ timeout: 30_000 })
  await start.click()
}

/** Waits for the party to play; the stage asks for a tap when the browser blocks playback, and gets it. */
export async function expectStagePlaying(page: Page): Promise<void> {
  const stage = page.getByRole('region', { name: 'Party video' })
  await expect(async () => {
    const tap = stage.getByRole('button', { name: 'Tap to play', exact: true })
    if (await tap.isVisible()) await tap.click()
    expect((await stageVideo(page)).paused).toBe(false)
  }).toPass({ timeout: 30_000 })
}

/** One stored report, dated by its arrival on the database clock. */
export interface StoredReport {
  user: string
  /** Arrival on the database clock, in milliseconds since the epoch. */
  at: number
  position: number
  /** The member's own measure: position minus the party's position on its estimate of the server clock. */
  reportedDrift: number | null
  /** Position minus the party's position at the report's arrival, from the stored timeline. */
  serverDrift: number | null
  health: string | null
  state: string
  loaded: boolean
  item: string | null
  playState: string
}

/** A timeline change the recorder saw: the anchor moved to a new instant. */
export interface AnchorChange {
  at: number
  anchorAtMs: number
  anchorPosition: number
  playState: string
  deadlineKind: string | null
  item: string | null
}

export interface SteadyMember {
  user: string
  reports: number
  spanMs: number
  maxReportedDrift: number
  maxServerDrift: number
  /** Median of reported minus server drift: the member's clock error plus the usual delivery time. */
  medianClockGap: number
}

export interface SteadyResult {
  perUser: SteadyMember[]
  /** Largest gap between two members' reported drifts, each pair at most 2.5 s apart. */
  maxPairwise: number
  /** The same gap by the server's arrival-time measure, which carries each report's delivery time. */
  maxPairwiseServer: number
}

export interface ReconvergenceResult {
  user: string
  eventAtMs: number
  /** Milliseconds from the event to the first report after which the member stayed within bound. */
  ms: number | null
  medianClockGap: number | null
  reports: Pick<StoredReport, 'at' | 'position' | 'serverDrift' | 'reportedDrift' | 'health'>[]
}

/**
 * Reads the party's stored reports every few hundred milliseconds through the run's fixture
 * executor, keeps each report once, and dates it on the database clock by its lease expiry.
 *
 * A report carries the member's position and its drift, measured against the member's estimate of
 * the server clock when it sent the report. The recorder also measures each position against the
 * stored timeline at the report's arrival. That second measure needs no client clock but carries the
 * report's delivery time, a few milliseconds that now and then grow to a few hundred. Drift bounds
 * therefore apply to the reported drift, and the arrival measure checks it: the median difference
 * between the two over a window shows the member's clock error.
 */
export class SyncRecorder {
  readonly reports: StoredReport[] = []
  readonly anchors: AnchorChange[] = []
  /** Database clock minus the local clock, in milliseconds, from the latest read. */
  clockOffsetMs = 0
  latest: PartyReportsReceipt | null = null
  private readonly seen = new Map<string, number>()
  private running = false
  private loop: Promise<void> | null = null

  private readonly run: PartyRun
  readonly party: string

  private constructor(run: PartyRun, party: string) {
    this.run = run
    this.party = party
  }

  static async start(run: PartyRun, party: string, intervalMs = 300): Promise<SyncRecorder> {
    const recorder = new SyncRecorder(run, party)
    await recorder.read()
    recorder.running = true
    recorder.loop = (async () => {
      while (recorder.running) {
        await new Promise(resolveWait => setTimeout(resolveWait, intervalMs))
        if (recorder.running) await recorder.read()
      }
    })()
    return recorder
  }

  /** Reads once now, between the polls. */
  async read(): Promise<PartyReportsReceipt> {
    const sentAt = Date.now()
    const state = (await this.run.request<PartyReportsReceipt>({ op: 'party-reports', party: this.party })).receipt
    const receivedAt = Date.now()
    this.clockOffsetMs = state.nowMs - (sentAt + receivedAt) / 2
    const previous = this.latest
    this.latest = state
    if (state.anchorAtMs !== null && (state.anchorAtMs !== previous?.anchorAtMs || state.deadlineKind !== previous?.deadlineKind)) {
      this.anchors.push({
        at: state.nowMs,
        anchorAtMs: state.anchorAtMs,
        anchorPosition: state.anchorPosition,
        playState: state.playState,
        deadlineKind: state.deadlineKind,
        item: state.currentItem,
      })
    }
    for (const member of state.members) {
      if (member.leaseExpiresAtMs === null || member.position === null || this.seen.get(member.user) === member.leaseExpiresAtMs) {
        continue
      }
      this.seen.set(member.user, member.leaseExpiresAtMs)
      const at = member.leaseExpiresAtMs - LEASE_MS
      this.reports.push({
        user: member.user,
        at,
        position: member.position,
        reportedDrift: member.drift,
        serverDrift: member.state === 'following' ? partyDriftAt(state, member.position, at) : null,
        health: member.health,
        state: member.state,
        loaded: member.loaded,
        item: state.currentItem,
        playState: state.playState,
      })
    }
    return state
  }

  member(user: string): PartyMemberReport | undefined {
    return this.latest?.members.find(member => member.user === user)
  }

  /** The database instant of a local instant, by the latest measured offset. */
  dbTime(localMs = Date.now()): number {
    return localMs + this.clockOffsetMs
  }

  reportsOf(user: string, fromMs = -Infinity, toMs = Infinity): StoredReport[] {
    return this.reports.filter(report => report.user === user && report.at >= fromMs && report.at <= toMs)
  }

  /** Each member's largest drift in the window, and the largest gap between two members. */
  steady(users: string[], fromMs: number, toMs: number): SteadyResult {
    const window = this.reports.filter(report => users.includes(report.user) && report.at >= fromMs && report.at <= toMs)
    const perUser = users.map(user => {
      const reports = window.filter(report => report.user === user)
      const measured = reports.filter(report => report.reportedDrift !== null && report.serverDrift !== null)
      return {
        user,
        reports: reports.length,
        spanMs: reports.length > 1 ? reports.at(-1)!.at - reports[0]!.at : 0,
        // A report without a drift is a member who did not follow the party, which no bound allows.
        maxReportedDrift: Math.max(...reports.map(report => Math.abs(report.reportedDrift ?? Infinity))),
        maxServerDrift: Math.max(...measured.map(report => Math.abs(report.serverDrift!))),
        medianClockGap: median(measured.map(report => report.reportedDrift! - report.serverDrift!)) ?? Infinity,
      }
    })
    let maxPairwise = 0
    let maxPairwiseServer = 0
    for (const report of window) {
      for (const other of users.filter(user => user !== report.user)) {
        const latest = window.filter(entry => entry.user === other && entry.at <= report.at).at(-1)
        if (!latest || report.at - latest.at > 2_500) continue
        maxPairwise = Math.max(maxPairwise, Math.abs((report.reportedDrift ?? Infinity) - (latest.reportedDrift ?? -Infinity)))
        if (report.serverDrift !== null && latest.serverDrift !== null) {
          maxPairwiseServer = Math.max(maxPairwiseServer, Math.abs(report.serverDrift - latest.serverDrift))
        }
      }
    }
    return { perUser, maxPairwise, maxPairwiseServer }
  }

  /**
   * How long after the event the member came back within the bound: the first report after the
   * event from which every report up to the window's end has a drift within it.
   */
  reconvergence(user: string, eventAtMs: number, untilMs: number): ReconvergenceResult {
    const reports = this.reportsOf(user, eventAtMs, untilMs)
    let settled: StoredReport | null = null
    for (const report of reports) {
      const within = report.reportedDrift !== null && Math.abs(report.reportedDrift) <= SYNC_BOUND_SECONDS
      if (!within) settled = null
      else settled ??= report
    }
    const after = settled === null ? [] : reports.filter(report => report.at >= settled!.at && report.serverDrift !== null)
    return {
      user,
      eventAtMs,
      ms: settled === null ? null : settled.at - eventAtMs,
      medianClockGap: median(after.map(report => report.reportedDrift! - report.serverDrift!)),
      reports: reports.map(({ at, position, serverDrift, reportedDrift, health }) => ({ at, position, serverDrift, reportedDrift, health })),
    }
  }

  /** Waits until the database clock passes the instant, reading as it goes. */
  async until(dbMs: number): Promise<void> {
    while (this.dbTime() < dbMs) {
      await new Promise(resolveWait => setTimeout(resolveWait, Math.min(500, Math.max(10, dbMs - this.dbTime()))))
    }
    await this.read()
  }

  async stop(): Promise<void> {
    this.running = false
    await this.loop
  }
}

function median(values: number[]): number | null {
  if (values.length === 0) return null
  const sorted = [...values].sort((a, b) => a - b)
  const middle = Math.floor(sorted.length / 2)
  return sorted.length % 2 === 1 ? sorted[middle]! : (sorted[middle - 1]! + sorted[middle]!) / 2
}

/** Steady drift bounds: every member within the bound, members within it of each other, clocks sound. */
export function expectSteady(result: SteadyResult, minimumSpanMs: number): void {
  for (const member of result.perUser) {
    expect.soft(member.spanMs, `${member.user} reported across the window`).toBeGreaterThanOrEqual(minimumSpanMs)
    expect.soft(member.maxReportedDrift, `${member.user} stayed within the bound`).toBeLessThanOrEqual(SYNC_BOUND_SECONDS)
    expect.soft(Math.abs(member.medianClockGap), `${member.user}'s reported drift agrees with the server clock`).toBeLessThanOrEqual(CLOCK_GAP_LIMIT_SECONDS)
  }
  expect.soft(result.maxPairwise, 'members stayed within the bound of each other').toBeLessThanOrEqual(SYNC_BOUND_SECONDS)
}

/** A member came back within the bound in time, with a drift the server clock agrees with. */
export function expectReconverged(result: ReconvergenceResult, what: string): void {
  expect.soft(result.ms, `${result.user} came back within the bound after ${what}`).not.toBeNull()
  expect.soft(result.ms ?? Infinity, `${result.user} came back within ${RECONVERGENCE_LIMIT_MS} ms after ${what}`).toBeLessThanOrEqual(RECONVERGENCE_LIMIT_MS)
  expect.soft(Math.abs(result.medianClockGap ?? Infinity), `${result.user}'s drift after ${what} agrees with the server clock`).toBeLessThanOrEqual(CLOCK_GAP_LIMIT_SECONDS)
}

/** Writes measured numbers to the report and the console, so a run's figures can be recorded. */
export async function recordNumbers(testInfo: TestInfo, name: string, numbers: unknown): Promise<void> {
  const body = JSON.stringify(numbers, null, 2)
  console.log(`[${testInfo.project.name}] ${name}: ${JSON.stringify(numbers)}`)
  await testInfo.attach(name, { body, contentType: 'application/json' })
}

/**
 * A member's network link: a local HTTP CONNECT proxy the member's browser context goes through.
 * While throttled it lets through at most the given bytes per second toward the browser, as a slow
 * network does; requests from the browser pass at full speed. Page routes cannot hold media in
 * Chromium, whose media requests bypass request interception, so the link throttles below the page.
 */
export class ThrottledLink {
  /** Bytes the link held back toward the browser while throttled. */
  delayedBytes = 0
  private bytesPerSecond: number | null = null
  private readonly sockets = new Set<Socket>()
  private readonly server: Server

  private constructor() {
    this.server = createServer(client => this.accept(client))
  }

  static async start(): Promise<ThrottledLink> {
    const link = new ThrottledLink()
    await new Promise<void>(resolveListen => link.server.listen(0, '127.0.0.1', resolveListen))
    return link
  }

  get proxy(): { server: string } {
    return { server: `http://127.0.0.1:${(this.server.address() as AddressInfo).port}` }
  }

  throttle(bytesPerSecond: number): void {
    this.bytesPerSecond = bytesPerSecond
  }

  release(): void {
    this.bytesPerSecond = null
  }

  async close(): Promise<void> {
    for (const socket of this.sockets) socket.destroy()
    await new Promise<void>(resolveClose => this.server.close(() => resolveClose()))
  }

  private accept(client: Socket): void {
    this.sockets.add(client)
    client.on('close', () => this.sockets.delete(client))
    client.on('error', () => client.destroy())
    client.once('data', head => {
      const target = /^CONNECT ([^\s:]+):(\d+) /.exec(head.toString('latin1'))
      if (!target) {
        client.end('HTTP/1.1 405 Method Not Allowed\r\n\r\n')
        return
      }
      const upstream = connect(Number(target[2]), target[1]!, () => {
        client.write('HTTP/1.1 200 Connection Established\r\n\r\n')
        client.pipe(upstream)
        this.pump(upstream, client)
      })
      this.sockets.add(upstream)
      upstream.on('close', () => {
        this.sockets.delete(upstream)
        client.destroy()
      })
      upstream.on('error', () => upstream.destroy())
      client.on('close', () => upstream.destroy())
    })
  }

  /** Carries the server's bytes to the browser, a tenth of a second's allowance at a time while throttled. */
  private pump(upstream: Socket, client: Socket): void {
    upstream.on('data', (chunk: Buffer) => {
      if (this.bytesPerSecond === null) {
        if (!client.write(chunk)) {
          upstream.pause()
          client.once('drain', () => upstream.resume())
        }
        return
      }
      upstream.pause()
      this.delayedBytes += chunk.length
      const send = (rest: Buffer) => {
        if (client.destroyed) return
        const allowance = this.bytesPerSecond === null ? rest.length : Math.max(1, Math.floor(this.bytesPerSecond / 10))
        client.write(rest.subarray(0, allowance))
        if (rest.length > allowance) setTimeout(() => send(rest.subarray(allowance)), 100)
        else upstream.resume()
      }
      send(chunk)
    })
  }
}

/**
 * Carries the page's live socket and can stop carrying it both ways, as a laptop going to sleep
 * does: the server hears no more reports, and the page sees no close.
 */
export class SocketGate {
  asleep = false

  static async install(page: Page): Promise<SocketGate> {
    const gate = new SocketGate()
    await page.routeWebSocket(url => url.searchParams.has('ticket'), socket => {
      if (gate.asleep) return
      const server = socket.connectToServer()
      socket.onMessage(message => {
        if (!gate.asleep) server.send(message)
      })
      server.onMessage(message => {
        if (!gate.asleep) socket.send(message)
      })
    })
    return gate
  }

  sleep(): void {
    this.asleep = true
  }
}

/** The party stage's video element: where it plays and what it holds. */
export async function stageVideo(page: Page): Promise<{ time: number; paused: boolean; bufferedEnd: number; duration: number }> {
  return page.evaluate(() => {
    const video = document.querySelector('video')
    if (!video) throw new Error('The page shows no video.')
    const ranges = Array.from({ length: video.buffered.length }, (_, index) => video.buffered.end(index))
    return { time: video.currentTime, paused: video.paused, bufferedEnd: Math.max(0, ...ranges), duration: video.duration }
  })
}

/** Seeks through the stage's timeline with one pointer press at the fraction of its length. */
export async function seekStageTo(page: Page, fraction: number): Promise<void> {
  const stage = page.getByRole('region', { name: 'Party video' })
  const timeline = stage.locator('[data-slot="slider"]').filter({ has: page.getByRole('slider', { name: 'Seek video', exact: true }) })
  const bounds = await timeline.boundingBox()
  if (!bounds) throw new Error('The party timeline is not visible.')
  await stage.hover()
  await timeline.click({ position: { x: bounds.width * fraction, y: bounds.height / 2 } })
}

/** The position's drift from the party's stored timeline at the instant; null before its anchor. */
export function partyDriftAt(state: PartyReportsReceipt, position: number, at: number): number | null {
  if (state.anchorAtMs === null || at < state.anchorAtMs) return null
  const target = state.playState === 'playing'
    ? state.anchorPosition + (at - state.anchorAtMs) / 1_000
    : state.anchorPosition
  return position - target
}

/** Every member's video plays, and the party's stored timeline plays. */
export async function expectPartyPlaying(recorder: SyncRecorder, members: PartyBrowser[]): Promise<void> {
  await expect.poll(() => recorder.latest?.playState, { timeout: 30_000 }).toBe('playing')
  for (const member of members) await expectStagePlaying(member.page)
}

/**
 * Invites the member by name, joins them from the party link and waits until the server stores
 * their first report; answers their join instant on the database clock.
 */
export async function admit(host: PartyBrowser, member: PartyBrowser, partyId: string, recorder: SyncRecorder): Promise<number> {
  await inviteByName(host.page, member.user.name)
  await joinFromLink(member.page, partyId)
  await expect.poll(() => recorder.member(member.user.publicId)?.leaseExpiresAtMs ?? null, { timeout: 60_000 }).not.toBeNull()
  return recorder.member(member.user.publicId)!.joinedAtMs
}

/** The anchor instant of the timeline after a seek near the position, on the database clock. */
export async function anchorNear(recorder: SyncRecorder, after: number, position: number): Promise<number> {
  const near = () => {
    const latest = recorder.latest
    return latest !== null && latest.anchorAtMs !== null && latest.anchorAtMs > after
      && Math.abs(latest.anchorPosition - position) < 15
  }
  await expect.poll(near, { timeout: 15_000 }).toBe(true)
  return recorder.latest!.anchorAtMs!
}

/** Measures and checks how soon the member came back within the bound after the event. */
export function expectReconvergedAfter(recorder: SyncRecorder, user: string, eventAt: number, until: number, what: string): ReconvergenceResult {
  const result = recorder.reconvergence(user, eventAt, until)
  expectReconverged(result, what)
  return result
}
