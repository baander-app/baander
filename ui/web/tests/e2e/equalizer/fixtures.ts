import { expect, type Browser, type Page } from '@playwright/test'
import type { VersionedEqSettings } from '../../../src/features/settings/settings-actions'
import { login, type FixtureUser } from '../live-updates/capacity-fixtures'

export interface SavedProfile {
  publicId: string
  name: string
  payload: VersionedEqSettings
  version: number
  revision?: number
  updatedAt: string
}

export async function openInstallation(browser: Browser, baseURL: string | undefined, user: FixtureUser, name: string) {
  const context = await browser.newContext({
    baseURL,
    ignoreHTTPSErrors: true,
    serviceWorkers: 'block',
    viewport: { width: 1440, height: 1000 },
  })
  try {
    await context.addInitScript((label) => localStorage.setItem('baander-device-name', label), name)
    const page = await context.newPage()
    // Playback restoration also writes shared layout; this suite keeps that independent of EQ.
    await context.route('**/api/user/layout-preferences/', async route => {
      if (route.request().method() !== 'PUT') return route.fallback()
      const { version, payload } = route.request().postDataJSON() as { version: number; payload: unknown }
      return route.fulfill({ json: { data: { version, payload } } })
    })
    await login(page, user)
    return { context, page }
  } catch (error) {
    await context.close()
    throw error
  }
}

export async function openInstallations(browser: Browser, baseURL: string | undefined, user: FixtureUser, names: string[]) {
  const installations: Awaited<ReturnType<typeof openInstallation>>[] = []
  try {
    for (const name of names) installations.push(await openInstallation(browser, baseURL, user, name))
    return installations
  } catch (error) {
    await Promise.all(installations.map(installation => installation.context.close()))
    throw error
  }
}

export async function applyWorkingSettings(page: Page, patch: Record<string, unknown>) {
  return page.evaluate(async (settings) => {
    const path = '/src/features/equalizer/stores/eq-settings.ts'
    const module = await import(/* @vite-ignore */ path)
    module.applyEqSettings(settings)
    return module.captureEqSettings()
  }, patch) as Promise<VersionedEqSettings>
}

export async function createProfile(page: Page, name: string): Promise<SavedProfile> {
  await page.getByRole('button', { name: '+ New', exact: true }).click()
  await page.getByPlaceholder('Profile name', { exact: true }).fill(name)
  const response = page.waitForResponse((answer) =>
    new URL(answer.url()).pathname === '/api/user/eq-profiles/'
    && answer.request().method() === 'POST')
  await page.getByRole('button', { name: 'Create', exact: true }).click()
  const answer = await response
  expect(answer.status()).toBe(201)
  return (await answer.json()).data as SavedProfile
}

export async function selectProfile(page: Page, name: string) {
  const row = page.getByRole('group', { name, exact: true })
  await expect(row).toBeVisible()
  const activated = page.waitForResponse(response => response.request().method() === 'POST'
    && /^\/api\/user\/eq-profiles\/[^/]+\/activate$/.test(new URL(response.url()).pathname)
    && response.status() === 200)
  await row.getByRole('button', { name: `Use ${name}`, exact: true }).click()
  await activated
  await expect.poll(() => page.evaluate(async () => {
    const path = '/src/features/equalizer/stores/eq-profiles-store.ts'
    const { useEqProfilesStore } = await import(/* @vite-ignore */ path)
    const state = useEqProfilesStore.getState()
    return state.profiles.find((profile: SavedProfile) => profile.publicId === state.activeProfileId)?.name ?? null
  })).toBe(name)
}

export async function readAppliedGraph(page: Page) {
  return page.evaluate(async () => {
    const profilePath = '/src/features/equalizer/stores/eq-profiles-store.ts'
    const servicePath = '/src/features/player/services/audio-service.ts'
    const settingsPath = '/src/features/equalizer/stores/eq-settings.ts'
    const [{ useEqProfilesStore }, { audioService }, { captureEqSettings }] = await Promise.all([
      import(/* @vite-ignore */ profilePath),
      import(/* @vite-ignore */ servicePath),
      import(/* @vite-ignore */ settingsPath),
    ])
    const state = useEqProfilesStore.getState()
    const profile = state.profiles.find((item: SavedProfile) => item.publicId === state.activeProfileId)
    // Inspect existing native nodes; no test bridge or replacement graph is installed.
    const processor = audioService.getProcessor() as {
      parametricFilters: Array<BiquadFilterNode | IIRFilterNode>
      preampNode: GainNode
      context: AudioContext
    } | null
    if (!processor) return null
    const frequencies = new Float32Array([73, 317, 1100, 6700, 12000])
    const magnitude = new Float32Array(frequencies.length)
    const phase = new Float32Array(frequencies.length)
    const response = Array.from(frequencies, () => processor.preampNode.gain.value)
    for (const filter of processor.parametricFilters) {
      filter.getFrequencyResponse(frequencies, magnitude, phase)
      magnitude.forEach((value, index) => { response[index] *= value })
    }
    return {
      profileId: state.activeProfileId,
      revision: profile?.revision ?? profile?.version,
      profileRevisions: Object.fromEntries(state.profiles.map((item: SavedProfile) => [item.publicId, item.version])),
      settings: captureEqSettings() as VersionedEqSettings,
      responseDb: response.map(value => 20 * Math.log10(value)),
      preampGain: processor.preampNode.gain.value,
      sampleRate: processor.context.sampleRate,
      contextState: processor.context.state,
    }
  })
}

export async function readWorkingSettings(page: Page): Promise<VersionedEqSettings> {
  return page.evaluate(async () => {
    const path = '/src/features/equalizer/stores/eq-settings.ts'
    return (await import(/* @vite-ignore */ path)).captureEqSettings()
  })
}

export async function assignNamedOutput(page: Page, name: string, profileId: string) {
  const panel = page.getByRole('region', { name: 'Output profiles' })
  await panel.getByRole('textbox', { name: 'Output name' }).fill(name)
  await panel.getByRole('button', { name: 'Use named output', exact: true }).click()
  await panel.getByRole('combobox', { name: 'Output profile', exact: true }).selectOption(profileId)
  await panel.getByRole('button', { name: 'Assign profile', exact: true }).click()
  await expect(panel.getByRole('status')).toContainText('Output assignment saved.')
  await expect(panel.getByRole('button', { name: 'Assign profile', exact: true })).toBeFocused()
}
