import type { Page } from '@playwright/test'
import { expectReadable } from '../styling/helpers'
import { SCAN_MESSAGE } from './fixture-state'
import { expect, pushSwitch, signIn, stateOf, test } from './helpers'

const heading = (page: Page) => page.getByRole('heading', { name: 'Notifications', level: 2 })
const sidewaysOverflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - innerWidth)

test.describe('the settings of notifications', () => {
  for (const [width, height] of [[390, 844], [1440, 900]] as const) {
    test(`scroll in their own area alone, ${width} px wide`, async ({ page }) => {
      await page.setViewportSize({ width, height })
      await signIn(page, 'ghita', '/settings')
      await expect(page.getByRole('heading', { name: 'Notifications', level: 2 })).toBeVisible()
      // The devices and the keys at the end load last.
      await page.waitForTimeout(1_500)
      const scrolling = await page.evaluate(() => [...document.querySelectorAll('*')]
        .filter(element => element.scrollHeight > element.clientHeight + 1
          && (element === document.scrollingElement || /auto|scroll/.test(getComputedStyle(element).overflowY)))
        .map(element => element === document.scrollingElement ? 'the whole page' : element.querySelector('h2')?.textContent ?? element.tagName))

      expect(scrolling.filter(area => area !== 'NAV'), 'one area scrolls, and it holds the settings').toHaveLength(1)
      expect(scrolling).not.toContain('the whole page')
    })
  }

  for (const width of [320, 390, 1440]) {
    test(`are reached from the list behind the bell, ${width} px wide`, async ({ page }) => {
      await page.setViewportSize({ width, height: 844 })
      await signIn(page, 'ghita', '/music')
      await page.getByRole('button', { name: '2 unread notifications' }).click()
      const list = page.getByRole('dialog', { name: 'Notifications' })
      const link = list.getByRole('link', { name: 'Choose notifications' })
      const all = list.getByRole('button', { name: 'Mark all read' })
      const title = list.getByText('Notifications', { exact: true })
      // The list fades in, and its words can be read once it has.
      for (const word of [link, all, title]) await expect(() => expectReadable(word)).toPass({ timeout: 5_000 })
      const frame = (await list.boundingBox())!
      const end = (await all.boundingBox())!
      expect(end.x + end.width, 'the actions stay inside the list').toBeLessThanOrEqual(frame.x + frame.width)
      expect(await list.evaluate(element => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0)
      await link.press('Enter')

      await expect(page).toHaveURL('/settings#notifications')
      await expect(list).toBeHidden()
      await expect(heading(page)).toBeInViewport()
      await expect(heading(page)).toBeFocused()
      // The settings above have loaded by then, and the section is where it was.
      await page.waitForTimeout(1_500)
      const top = (await heading(page).boundingBox())!.y
      expect(top).toBeGreaterThanOrEqual(0)
      expect(top).toBeLessThan(200)
      expect(await page.evaluate(() => scrollY), 'the sidebar and the player stay where they are').toBe(0)
      await page.keyboard.press('Tab')
      await expect(pushSwitch(page)).toBeFocused()
    })

    test(`show all switches, ${width} px wide`, async ({ page, request }) => {
      await page.setViewportSize({ width, height: 844 })
      await signIn(page, 'ghita', '/settings#notifications')
      const kinds = page.getByRole('list').filter({ has: page.getByText('Library scans') })
      await expect(kinds.getByRole('switch')).toHaveCount(11)
      const frame = (await kinds.boundingBox())!
      for (const one of await kinds.getByRole('switch').all()) {
        const box = (await one.boundingBox())!
        expect(box.x).toBeGreaterThanOrEqual(frame.x - 1)
        expect(box.x + box.width).toBeLessThanOrEqual(frame.x + frame.width + 1)
      }
      const columns = await Promise.all(['New episodes', 'Invitations', 'Library scans', 'Security']
        .map(async kind => (await kinds.getByRole('switch', { name: `${kind} Push` }).boundingBox())!.x))
      expect(new Set(columns.map(Math.round)).size, 'the switches of a channel stand below each other').toBe(1)
      expect(await sidewaysOverflow(page)).toBeLessThanOrEqual(0)

      const email = kinds.getByRole('switch', { name: 'Invitations Email' })
      await email.focus()
      await page.keyboard.press('Space')
      await expect(email).toBeChecked()
      await expect.poll(async () => (await stateOf(request)).choices.find(({ category, channel }) => category === 'party' && channel === 'email')?.enabled).toBe(true)
      await page.reload()
      await expect(email).toBeChecked()
    })
  }
})

test.describe('the page of a notification', () => {
  test('has its whole text for a member', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 740 })
    await signIn(page, 'ghita', '/music')
    await page.getByRole('button', { name: '2 unread notifications' }).click()
    await page.getByRole('button', { name: new RegExp(SCAN_MESSAGE.title) }).click()

    await expect(page).toHaveURL(`/notifications/${SCAN_MESSAGE.publicId}`)
    await expect(page.getByRole('heading', { level: 1, name: SCAN_MESSAGE.title })).toBeVisible()
    await expect(page.getByRole('article')).toContainText(SCAN_MESSAGE.body)
    await expect(page.getByRole('dialog', { name: 'Notifications' })).toBeHidden()
    await expect(page.getByRole('button', { name: '1 unread notification' })).toBeVisible()
    expect(await sidewaysOverflow(page)).toBeLessThanOrEqual(0)
  })

  test('has a link to the administration for an administrator, and stays until it is pressed', async ({ page }) => {
    const address = `/notifications/${SCAN_MESSAGE.publicId}`
    await signIn(page, 'ove', address)
    const link = page.getByRole('link', { name: 'Open in Admin' })
    await expect(link).toBeVisible()
    await expect(page).toHaveURL(address)
    await link.press('Enter')

    await expect(page).toHaveURL('/admin/library')
  })

  test('says that it is gone', async ({ page }) => {
    await signIn(page, 'ghita', '/notifications/sampleMessage00000009')

    await expect(page.getByRole('alert')).toHaveText('This notification is gone.')
  })
})
