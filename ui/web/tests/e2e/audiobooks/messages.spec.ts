import { expect, test, type Page } from '@playwright/test'
import { expectReadable } from '../styling/helpers'
import { reachLoopback } from './loopback'
import { MESSAGES, serveSampleMessages } from './sample-messages'
import { EPISODE, serveSamplePodcasts, SHOW } from './sample-podcasts'

const SHOW_PATH = `/podcasts/shows/${SHOW}`
const REFUSED = 'Could not change the notifications of the show. Try again.'

test.beforeEach(async ({ context, baseURL }, testInfo) => {
  if (testInfo.project.name === 'webkit') await reachLoopback(context, baseURL!)
})

const choice = (page: Page) => page.getByRole('switch', { name: 'Tell me about new episodes' })

/** Opens the list of messages by keyboard, on the page with all shows. */
async function openMessages(page: Page) {
  await page.goto('/podcasts/shows?sidebar')
  await page.getByRole('button', { name: '2 unread notifications' }).focus()
  await page.keyboard.press('Enter')
  const list = page.getByRole('dialog', { name: 'Notifications' })
  await expect(list).toBeVisible()
  return list
}

test('turns messages about new episodes on by keyboard, and keeps them off after two quick presses', async ({ page }) => {
  const writes = await serveSamplePodcasts(page)
  const write = (notify: boolean) => ({ path: `/api${SHOW_PATH}/messages`, body: { notify } })
  await page.goto(SHOW_PATH)
  await expect(choice(page)).not.toBeChecked()
  await page.getByRole('button', { name: 'Speed: 1×' }).focus()
  await page.keyboard.press('Tab')
  await expect(choice(page)).toBeFocused()
  await page.keyboard.press('Space')
  await expect(choice(page)).toBeChecked()
  await expect.poll(() => writes).toEqual([write(true)])
  await page.reload()
  await expect(choice(page)).toBeChecked()

  await page.getByText('Tell me about new episodes').click()
  await expect.poll(() => writes).toHaveLength(2)
  await choice(page).dblclick()
  await expect.poll(() => writes).toEqual([true, false, true, false].map(write))
  await expect(choice(page)).not.toBeChecked()
})

test('puts the switch back when the server refuses', async ({ page }) => {
  await serveSamplePodcasts(page)
  await page.goto(SHOW_PATH)
  await page.route('**/messages', route => route.fulfill({ status: 503, json: {} }), { times: 1 })
  await choice(page).click()
  await expect(page.getByText(REFUSED)).toBeVisible()
  await expect(choice(page)).not.toBeChecked()

  await choice(page).click()
  await expect(choice(page)).toBeChecked()
})

test('fits long texts of messages on a narrow phone, and opens the episode of one', async ({ page }) => {
  await page.setViewportSize({ width: 360, height: 740 })
  await serveSamplePodcasts(page)
  const read = await serveSampleMessages(page)
  const list = await openMessages(page)
  for (const { title, body } of Object.values(MESSAGES)) {
    for (const [text, lines] of [[title, 1], [body, 2]] as const) {
      const line = list.getByText(text, { exact: true })
      await expectReadable(line)
      const shown = await line.evaluate(element => element.clientHeight / Number.parseFloat(getComputedStyle(element).lineHeight))
      expect(Math.round(shown), text).toBeLessThanOrEqual(lines)
    }
  }
  const message = list.getByRole('button', { name: MESSAGES.episode.title })
  const colour = await message.locator('div').first().boundingBox()
  expect(colour!.height, 'the colour of its kind stands beside all lines of a message').toBeGreaterThan(40)
  expect(await list.evaluate(element => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0)
  expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(0)

  await message.focus()
  await page.keyboard.press('Enter')
  await expect(page).toHaveURL(`/podcasts/episodes/${EPISODE}`)
  await expect(list).toBeHidden()
  await expect(page.getByRole('heading', { level: 1 })).toContainText('The old pier')
  await expect(page.getByRole('button', { name: '1 unread notification' })).toBeVisible()
  expect(read).toEqual([MESSAGES.episode.publicId])
})

test('opens the show of several new episodes, whose page says that it is gone', async ({ page }) => {
  await serveSamplePodcasts(page)
  const read = await serveSampleMessages(page)
  const list = await openMessages(page)
  await list.getByRole('button', { name: MESSAGES.several.title }).click()

  await expect(page).toHaveURL(`/podcasts/shows/${MESSAGES.several.podcast.show}`)
  await expect(page.getByRole('alert')).toHaveText('This show is no longer in your libraries.')
  expect(read).toEqual([MESSAGES.several.publicId])
})
