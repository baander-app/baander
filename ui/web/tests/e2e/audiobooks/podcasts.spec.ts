import { expect, test, type Page } from '@playwright/test'
import { reachLoopback } from './loopback'
import { CROWDED_OUT, EPISODE, FEED, OLD_EPISODE, SAVED_LIST, serveSamplePodcasts, SHOW } from './sample-podcasts'

const SHOW_PATH = `/podcasts/shows/${SHOW}`
const EPISODE_PATH = `/podcasts/episodes/${EPISODE}`
const PHONE = { width: 390, height: 844 }

test.beforeEach(async ({ context, baseURL }, testInfo) => {
  if (testInfo.project.name === 'webkit') await reachLoopback(context, baseURL!)
})

const played = (page: Page) => page.evaluate(() => document.documentElement.dataset.played)
/** What the playback session would have been asked to load. */
const sent = (page: Page) => page.evaluate(() => document.documentElement.dataset.sent)
const wait = (page: Page) => page.getByRole('group', { name: 'Episode on its way' })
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

test('subscribes by keyboard, and plays the newest episode and an old one', async ({ page }) => {
  const writes = await serveSamplePodcasts(page)
  await page.goto('/podcasts')
  await page.getByRole('button', { name: 'Subscribe' }).focus()
  await page.keyboard.press('Enter')
  const dialog = page.getByRole('dialog', { name: 'Subscribe to a podcast' })
  const field = dialog.getByRole('textbox', { name: 'Address of the podcast' })
  await expect(field).toBeFocused()
  await expect(dialog).toContainText('Everybody who can open Family podcasts will see this podcast.')

  await field.fill('https://baander.app')
  await field.press('Enter')
  await expect(dialog.getByRole('alert')).toHaveText('There is no podcast at this address.')
  await expect(field).toHaveValue('https://baander.app')
  await field.fill(FEED)
  await field.press('Enter')
  await expect(dialog).toBeHidden()
  await expect(page).toHaveURL(SHOW_PATH)
  await expect(page.getByRole('heading', { name: 'Harbour Talk' })).toBeFocused()
  expect(writes.map(({ body }) => (body as { address: string }).address)).toEqual(['https://baander.app', FEED])

  await page.getByRole('button', { name: /^Play The old pier/ }).click()
  await expect.poll(() => sent(page)).toBe(`${EPISODE} from 0`)
  await expect(wait(page)).toBeHidden()

  await page.getByRole('button', { name: 'Newest first' }).click()
  await page.getByRole('menuitemradio', { name: 'Oldest first' }).click()
  await page.getByRole('button', { name: 'Play Walk 1', exact: true }).dblclick()
  await expect(wait(page)).toContainText('Getting the episode…')
  await expect(wait(page)).toContainText('40%')
  await expect(page.getByRole('button', { name: 'Pause Walk 1', exact: true })).toBeVisible()
  await expect.poll(() => sent(page)).toBe(`${OLD_EPISODE} from 0`)
  await expect(wait(page)).toBeHidden()
})

test('gives the wait up, and tries again after the storage was full, on a phone', async ({ page }) => {
  await page.setViewportSize(PHONE)
  await serveSamplePodcasts(page)
  await page.goto(SHOW_PATH)
  await page.getByRole('button', { name: 'Newest first' }).click()
  await page.getByRole('menuitemradio', { name: 'Oldest first' }).click()
  await page.getByRole('button', { name: 'Play Walk 2', exact: true }).click()
  await expect(wait(page)).toContainText('There is no room for this episode. An administrator can raise the limit for podcasts.')
  expect(await overflow(page)).toBeLessThanOrEqual(0)
  await page.getByRole('button', { name: 'Try again' }).click()
  await expect.poll(() => sent(page)).toBe(`${CROWDED_OUT} from 0`)

  await page.getByRole('button', { name: 'Play Walk 1', exact: true }).click()
  await expect(wait(page)).toContainText('40%')
  await wait(page).getByRole('button', { name: 'Cancel' }).click()
  await expect(wait(page)).toBeHidden()
  await expect(page.getByRole('button', { name: 'Play Walk 1', exact: true })).toBeVisible()
  await page.waitForTimeout(3_000)
  expect(await sent(page)).toBe(`${CROWDED_OUT} from 0`)
})

test('ends a subscription only after the question', async ({ page }) => {
  const writes = await serveSamplePodcasts(page)
  await page.goto(SHOW_PATH)
  const more = page.getByRole('button', { name: 'More' })
  const askToEnd = async () => {
    await more.click()
    await page.getByRole('menuitem', { name: 'End subscription' }).click()
  }
  const question = page.getByRole('dialog', { name: 'End the subscription to Harbour Talk?' })
  await askToEnd()
  await expect(question).toContainText('The podcast goes for everybody who can open Family podcasts')
  await question.getByRole('button', { name: 'Keep it' }).click()
  await expect(question).toBeHidden()
  await expect(more).toBeFocused()
  expect(writes).toEqual([])

  await askToEnd()
  await question.getByRole('button', { name: 'End subscription' }).click()
  await expect(page).toHaveURL('/podcasts')
  expect(writes).toEqual([{ path: `/api${SHOW_PATH}/subscription`, body: null }])
})

test('brings a list by keyboard, stops it and removes the note about what could not be added', async ({ page, browserName }) => {
  const writes = await serveSamplePodcasts(page, { noLists: 2 })
  // Chromium can take a key before it hears that a test waits for the file chooser, so this one listens from its start.
  page.on('filechooser', () => undefined)
  await page.goto('/podcasts')
  const opener = page.getByRole('button', { name: 'Subscribe' })
  const heading = page.getByRole('heading', { name: 'Podcasts', exact: true })
  await opener.focus()
  await page.keyboard.press('Enter')
  const dialog = page.getByRole('dialog', { name: 'Subscribe to a podcast' })
  await expect(dialog.getByRole('textbox', { name: 'Address of the podcast' })).toBeFocused()
  await page.keyboard.press('Tab')
  const bring = dialog.getByRole('button', { name: 'Bring a list' })
  await expect(bring).toBeFocused()
  const choose = async (name: string, contents: string) => {
    const chooser = page.waitForEvent('filechooser')
    await page.keyboard.press('Enter')
    await (await chooser).setFiles({ name, mimeType: 'text/xml', buffer: Buffer.from(contents) })
  }

  for (let attempt = 1; attempt <= 2; attempt++) {
    await choose('page.xml', '<html/>')
    await expect.poll(() => writes.length).toBe(attempt)
    await expect(dialog.getByRole('alert')).toHaveText('This is no list of podcasts. Look for an export as OPML in the other app.')
    await expect(bring).toBeFocused()
  }
  await choose('podcasts.opml', SAVED_LIST)
  await expect(dialog).toBeHidden()
  await expect(opener).toBeFocused()
  await expect(page.getByText('Bånder adds 34 podcasts, which takes about 4 minutes. You need not wait here.')).toBeVisible()

  await expect(page.getByText('32 podcasts of your list are still to come.')).toBeVisible()
  await page.keyboard.press('Tab')
  await expect(page.getByRole('button', { name: 'Stop' })).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(page.getByRole('button', { name: 'Stop' })).toBeHidden()
  await expect(heading).toBeFocused()

  await page.getByRole('button', { name: 'Show them' }).focus()
  await page.keyboard.press('Enter')
  const refused = page.getByRole('dialog', { name: 'Podcasts that could not be added' })
  await expect(refused.getByRole('listitem')).toHaveCount(2)
  await page.keyboard.press('Escape')
  await expect(page.getByRole('button', { name: 'Show them' })).toBeFocused()
  await page.keyboard.press('Enter')
  await refused.getByRole('button', { name: 'Remove this note' }).focus()
  await page.keyboard.press('Enter')
  await expect(refused).toBeHidden()
  await expect(heading).toBeFocused()
  await expect(page.getByText(/of your list could not be added/)).toBeHidden()

  const path = '/api/podcasts/subscriptions/list'
  const sent = (contents: string) => ({
    path: `${path}?library=sampleLibrary00000002`,
    type: 'application/octet-stream',
    // Playwright does not show what is in a file that WebKit sends.
    body: browserName === 'webkit' ? undefined : contents,
  })
  expect(writes).toEqual([
    sent('<html/>'),
    sent('<html/>'),
    sent(SAVED_LIST),
    { path: `${path}/waiting`, body: null },
    { path: `${path}/refused`, body: null },
  ])
})

test('saves the subscriptions as a file, and fits all about lists on a narrow phone', async ({ page }) => {
  await page.setViewportSize({ width: 360, height: 740 })
  await serveSamplePodcasts(page)
  await page.goto('/podcasts/shows')
  const download = page.waitForEvent('download')
  await page.getByRole('button', { name: 'Save my subscriptions' }).click()
  const file = await download
  expect(file.suggestedFilename()).toBe('podcasts.opml')
  const contents = await file.createReadStream()
  expect(Buffer.concat(await contents.toArray()).toString()).toBe(SAVED_LIST)
  expect(await overflow(page)).toBeLessThanOrEqual(0)

  await page.getByRole('button', { name: 'Subscribe' }).click()
  const chooser = page.waitForEvent('filechooser')
  await page.getByRole('button', { name: 'Bring a list' }).click()
  await (await chooser).setFiles({ name: 'podcasts.opml', mimeType: 'text/xml', buffer: Buffer.from(SAVED_LIST) })
  await page.getByRole('button', { name: 'Show them' }).click()
  const refused = page.getByRole('dialog', { name: 'Podcasts that could not be added' })
  await expect(refused.getByRole('button', { name: 'Remove this note' })).toBeInViewport({ ratio: 1 })
  for (const box of [refused, refused.getByRole('region')]) {
    expect(await box.evaluate(element => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0)
  }
  expect(await overflow(page)).toBeLessThanOrEqual(0)
})
