import { EPISODE_MESSAGE, SCAN_MESSAGE } from './fixture-state'
import {
  changePermission,
  expect,
  hang,
  open,
  pressNotification,
  pushSwitch,
  setState,
  signIn,
  signOut,
  stateOf,
  subscribedEndpoint,
  test,
  timesAsked,
  turnOnPush,
} from './helpers'

const EPISODE_PATH = `/podcasts/episodes/${EPISODE_MESSAGE.podcast.episode}`

test.describe('push notifications in this browser', () => {
  test('are turned on by one press, and the next start registers them without asking again', async ({ page, request }) => {
    await signIn(page, 'ghita', '/settings')
    await expect(pushSwitch(page)).toBeEnabled()
    await expect(pushSwitch(page)).not.toBeChecked()
    expect(await timesAsked(page)).toBe(0)
    await turnOnPush(page, request)
    expect(await timesAsked(page)).toBe(1)
    const endpoint = await subscribedEndpoint(page)
    expect((await stateOf(request)).registrations).toEqual([{ account: 'ghita', endpoint }])

    await page.reload()
    await expect(pushSwitch(page)).toBeChecked()
    await expect.poll(async () => (await stateOf(request)).registrations).toEqual([
      { account: 'ghita', endpoint },
      { account: 'ghita', endpoint },
    ])
    expect(await timesAsked(page)).toBe(0)
  })

  test('take a new address when the server holds the first for another account', async ({ page, request }) => {
    await setState(request, { refusals: [409] })
    await signIn(page, 'ghita', '/settings')
    await turnOnPush(page, request)

    expect((await stateOf(request)).registrations).toEqual([{ account: 'ghita', endpoint: await subscribedEndpoint(page) }])
  })

  test('are turned off in the browser and on the server', async ({ page, request }) => {
    await signIn(page, 'ghita', '/settings')
    await turnOnPush(page, request)
    const endpoint = await subscribedEndpoint(page)
    await pushSwitch(page).click()

    await expect(pushSwitch(page)).not.toBeChecked()
    await expect.poll(async () => (await stateOf(request)).removals).toEqual([endpoint])
    expect(await subscribedEndpoint(page)).toBeNull()
  })

  test('are turned off without a connection, and need one to be turned on', async ({ page, request, context }) => {
    await signIn(page, 'ghita', '/settings')
    await turnOnPush(page, request)
    await context.setOffline(true)
    await pushSwitch(page).click()
    await expect(pushSwitch(page)).not.toBeChecked()
    await expect.poll(() => subscribedEndpoint(page)).toBeNull()

    await pushSwitch(page).click()
    await expect(page.getByText('Could not turn on push notifications. Try again.')).toBeVisible()
    await expect(pushSwitch(page)).not.toBeChecked()
  })

  test('come back once a permission that was blocked is given back', async ({ page, request }) => {
    await signIn(page, 'ghita', '/settings')
    await turnOnPush(page, request)
    const first = await subscribedEndpoint(page)
    await changePermission(page, 'denied')
    await expect(pushSwitch(page)).toBeDisabled()
    await expect(page.getByText(/^You have blocked notifications from Bånder/)).toBeVisible()
    await changePermission(page, 'granted')

    await expect(pushSwitch(page)).toBeChecked()
    await expect.poll(async () => (await stateOf(request)).registrations).toHaveLength(2)
    const second = await subscribedEndpoint(page)
    expect(second).not.toBe(first)
    expect((await stateOf(request)).registrations.at(-1)).toEqual({ account: 'ghita', endpoint: second })
  })
})

test.describe('signing out', () => {
  test.beforeEach(async ({ page, request }) => {
    await signIn(page, 'ghita', '/settings')
    await turnOnPush(page, request)
  })

  test('ends push notifications, which come back with the same account alone', async ({ page, request }) => {
    const first = await subscribedEndpoint(page)
    await signOut(page)
    expect(await subscribedEndpoint(page)).toBeNull()

    await signIn(page, 'ove')
    await page.getByRole('link', { name: 'Settings', exact: true }).click()
    await expect(pushSwitch(page)).toBeEnabled()
    await expect(pushSwitch(page)).not.toBeChecked()
    expect(await subscribedEndpoint(page)).toBeNull()
    await signOut(page)

    await signIn(page, 'ghita')
    await expect.poll(async () => (await stateOf(request)).registrations).toHaveLength(2)
    const second = await subscribedEndpoint(page)
    expect(second).not.toBe(first)
    expect((await stateOf(request)).registrations.at(-1)).toEqual({ account: 'ghita', endpoint: second })
    expect(await timesAsked(page), 'the press of the first time is enough').toBe(1)
  })

  test('ends them without a connection', async ({ page, context }) => {
    await context.setOffline(true)
    await signOut(page)

    expect(await subscribedEndpoint(page)).toBeNull()
  })

  test('does not wait for a browser that gives no answer', async ({ page }) => {
    await hang(page)
    const startedAt = Date.now()
    await signOut(page)

    expect(Date.now() - startedAt).toBeLessThan(3_000)
  })
})

test.describe('a press on a push notification', () => {
  test('goes to the episode in the open window, without a reload and without stopping the music', async ({ page, request }) => {
    await signIn(page, 'ghita', '/settings')
    await expect(pushSwitch(page)).toBeVisible()
    await page.evaluate(async () => {
      // Ten seconds of silence, outside of React, as the player is outside of the pages.
      const samples = 80_000
      const wave = new DataView(new ArrayBuffer(44 + samples))
      const text = (at: number, value: string) => [...value].forEach((letter, index) => wave.setUint8(at + index, letter.charCodeAt(0)))
      text(0, 'RIFF'); wave.setUint32(4, 36 + samples, true); text(8, 'WAVEfmt '); wave.setUint32(16, 16, true)
      wave.setUint16(20, 1, true); wave.setUint16(22, 1, true); wave.setUint32(24, 8_000, true); wave.setUint32(28, 8_000, true)
      wave.setUint16(32, 1, true); wave.setUint16(34, 8, true); text(36, 'data'); wave.setUint32(40, samples, true)
      new Uint8Array(wave.buffer, 44).fill(128)
      const music = new Audio(URL.createObjectURL(new Blob([wave], { type: 'audio/wav' })))
      music.id = 'music'
      music.loop = true
      document.body.append(music)
      await music.play()
      document.querySelector('main')!.dataset.sameShell = 'yes'
    })
    await pressNotification(page, `/notifications/${EPISODE_MESSAGE.publicId}`)

    await expect(page).toHaveURL(EPISODE_PATH)
    await expect.poll(async () => (await stateOf(request)).windows).toEqual([{ action: 'focus', address: '/settings' }])
    const music = page.locator('#music')
    expect(await music.evaluate((element: HTMLAudioElement) => element.paused)).toBe(false)
    const heard = await music.evaluate((element: HTMLAudioElement) => element.currentTime)
    await expect.poll(() => music.evaluate((element: HTMLAudioElement) => element.currentTime)).not.toBe(heard)
    await expect(page.locator('main[data-same-shell]')).toBeVisible()
    expect((await stateOf(request)).notifications.find(({ publicId }) => publicId === EPISODE_MESSAGE.publicId)?.isRead).toBe(true)

    await page.goBack()
    await expect(page).toHaveURL('/settings')
  })

  test('opens a window when the open page does not answer', async ({ page, request }) => {
    await signIn(page, 'ghita', '/settings')
    await page.goto('/fixture/silent')
    const path = `/notifications/${SCAN_MESSAGE.publicId}`
    await pressNotification(page, path)

    await expect.poll(async () => (await stateOf(request)).windows).toEqual([{ action: 'open', address: path }])
    await expect(page).toHaveURL('/fixture/silent')
  })

  test('comes back to the notification after signing in', async ({ page }) => {
    await open(page, `/notifications/${EPISODE_MESSAGE.publicId}`)
    await expect(page).toHaveURL(/\/login$/)
    await signIn(page, 'ghita')

    await expect(page).toHaveURL(EPISODE_PATH)
  })
})
