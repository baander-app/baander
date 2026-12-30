import { expect, test, type Page } from '@playwright/test'
import { reachLoopback } from './loopback'
import { EPISODE, serveSamplePodcasts, SHOW } from './sample-podcasts'

const SHOW_PATH = `/podcasts/shows/${SHOW}`
const EPISODE_PATH = `/podcasts/episodes/${EPISODE}`
const PHONE = { width: 390, height: 844 }

test.beforeEach(async ({ context, baseURL }, testInfo) => {
  if (testInfo.project.name === 'webkit') await reachLoopback(context, baseURL!)
})

const played = (page: Page) => page.evaluate(() => document.documentElement.dataset.played)
const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - innerWidth)

test('goes through a show of 3,000 episodes by page, and back', async ({ page }) => {
  await serveSamplePodcasts(page)
  await page.goto(SHOW_PATH)
  const rows = page.getByRole('listitem')
  await expect(rows).toHaveCount(50)
  await page.getByRole('button', { name: 'Next' }).click()

  await expect(page.getByRole('link', { name: 'Walk 2950' })).toBeVisible()
  await expect(rows).toHaveCount(50)
  await page.getByRole('link', { name: 'Walk 2950' }).click()
  await page.goBack()
  await expect(page.getByRole('link', { name: 'Walk 2950' })).toBeVisible()

  await page.getByRole('button', { name: 'Newest first' }).click()
  await page.getByRole('menuitemradio', { name: 'Oldest first' }).click()
  await expect(rows.first().getByRole('link', { name: 'Walk 1', exact: true })).toBeVisible()
})

test('sets the speed of a show by keyboard, and gives the focus back', async ({ page }) => {
  const writes = await serveSamplePodcasts(page)
  await page.goto(SHOW_PATH)
  await page.getByRole('button', { name: 'Speed: 1×' }).focus()
  await page.keyboard.press('Enter')
  const speed = page.getByRole('dialog', { name: 'Speed of this show' })
  await speed.getByRole('button', { name: '1.5×' }).focus()
  await page.keyboard.press('Enter')

  const opener = page.getByRole('button', { name: 'Speed: 1.5×' })
  await expect(opener).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(speed).toBeHidden()
  await expect(opener).toBeFocused()
  expect(writes).toEqual([{ path: `/api${SHOW_PATH}/speed`, body: { speed: 1.5 } }])
})

test('plays from a chapter, and shows the notes of a feed as text with links', async ({ page }) => {
  await serveSamplePodcasts(page)
  await page.goto(EPISODE_PATH)
  await page.getByRole('button', { name: /^Stretch 3 / }).click()
  expect(await played(page)).toBe(`episode ${EPISODE} from 120`)

  const notes = page.getByRole('region', { name: 'Notes' })
  await expect(notes).toContainText('<b>Two neighbours</b> walk along the old pier.')
  await expect(notes.getByRole('link')).toHaveAttribute('href', 'https://baander.app/harbour-map')
})

test('reaches the end of the notes below the chapters on a phone', async ({ page }) => {
  await page.setViewportSize(PHONE)
  await serveSamplePodcasts(page)
  await page.goto(EPISODE_PATH)
  const [chapters, notes] = ['Chapters', 'Notes'].map(name => page.getByRole('region', { name }))
  await expect(chapters).toBeInViewport()
  expect((await notes.boundingBox())!.y).toBeLessThan(PHONE.height)
  const lastLine = page.getByText('Line 40 of the notes.')
  await lastLine.evaluate(line => line.scrollIntoView({ block: 'end' }))

  await expect(lastLine).toBeInViewport()
  expect(await overflow(page)).toBeLessThanOrEqual(0)
  await page.goto(SHOW_PATH)
  await expect(page.getByRole('listitem').first()).toBeVisible()
  expect(await overflow(page)).toBeLessThanOrEqual(0)
})

test('gives an episode the date that its file could not tell', async ({ page }) => {
  const writes = await serveSamplePodcasts(page)
  await page.goto(`${EPISODE_PATH}?details`)
  const opener = page.getByRole('complementary', { name: 'Details' }).getByRole('button', { name: 'Correct episode' })
  await opener.focus()
  await page.keyboard.press('Enter')
  const dialog = page.getByRole('dialog', { name: 'Correct episode' })
  const date = dialog.getByLabel('Date')
  await expect(date).toHaveValue('')

  await date.fill('2026-02-22')
  await dialog.getByRole('textbox', { name: 'Title' }).press('Enter')
  await expect(dialog).toBeHidden()
  await expect(opener).toBeFocused()
  expect(writes).toEqual([{ path: `/api/admin${EPISODE_PATH}`, body: { date: '2026-02-22' } }])
})
