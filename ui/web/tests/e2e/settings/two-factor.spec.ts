import { createHmac } from 'node:crypto'
import { expect, test, type Locator, type Page } from '@playwright/test'
import { loadPage } from '../auth/passkey-fixtures'
import { PartyRun } from '../party/party-fixtures'

const STEP_SECONDS = 30
const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'

/** An authenticator app. The server takes each code once, so every code is for a later step than the one before. */
class Authenticator {
  private readonly secret: Buffer
  private lastStep = 0

  constructor(key: string) {
    const bits = [...key.replaceAll(' ', '')].map((letter) => BASE32.indexOf(letter).toString(2).padStart(5, '0')).join('')
    const bytes = bits.match(/.{8}/g) ?? []
    this.secret = Buffer.from(bytes.map((byte) => Number.parseInt(byte, 2)))
  }

  /** The server accepts the step after the current one too, so only a code beyond that waits for the clock. */
  async nextCode(page: Page): Promise<string> {
    const step = Math.max(this.currentStep(), this.lastStep + 1)
    while (step > this.currentStep() + 1) await page.waitForTimeout(500)
    this.lastStep = step

    const counter = Buffer.alloc(8)
    counter.writeBigUInt64BE(BigInt(step))
    const digest = createHmac('sha1', this.secret).update(counter).digest()
    const offset = digest[digest.length - 1] & 0x0f
    const number = (digest.readUInt32BE(offset) & 0x7fffffff) % 1_000_000

    return String(number).padStart(6, '0')
  }

  private currentStep(): number {
    return Math.floor(Date.now() / 1000 / STEP_SECONDS)
  }
}

async function confirmPassword(page: Page, title: string, password: string): Promise<Locator> {
  const dialog = page.getByRole('dialog', { name: title })
  await dialog.getByLabel('Current password', { exact: true }).fill(password)
  return dialog
}

test('a member turns two-factor sign-in on, signs in with a code and turns it off', async ({ playwright, headless, baseURL }, testInfo) => {
  test.setTimeout(240_000)
  const run = await PartyRun.start(playwright.chromium, headless, baseURL, { people: [{ name: 'Tove' }] })
  try {
    const user = run.person(0)
    const { page } = await run.open(user)
    const setUp = page.getByRole('main').getByRole('button', { name: 'Set up', exact: true })
    await loadPage(page, '/settings', setUp)
    await setUp.click()

    const first = await confirmPassword(page, 'Set up two-factor sign-in', user.password)
    await first.getByRole('button', { name: 'Continue', exact: true }).click()
    const scan = page.getByRole('dialog', { name: 'Add Bånder to your authenticator app' })
    await expect(scan.getByRole('img', { name: 'QR code for your authenticator app' })).toBeVisible()
    await expect(first).toBeHidden()
    const code = scan.getByLabel('Authentication code', { exact: true })
    await expect(code).toBeFocused()
    const key = await scan.getByText(/^([A-Z2-7]{4} )+[A-Z2-7]{1,4}$/).innerText()

    const app = new Authenticator(key)
    await code.fill(await app.nextCode(page))
    await scan.getByRole('button', { name: 'Turn on', exact: true }).click()
    const turnOff = page.getByRole('main').getByRole('button', { name: 'Turn off', exact: true })
    await expect(turnOff).toBeVisible()
    await expect(scan).toBeHidden()

    const { page: later } = await run.openSignedOut('Tove on another device')
    await loadPage(later, '/login', later.getByRole('button', { name: /log in/i }))
    await later.getByLabel(/email/i).fill(user.email)
    await later.getByLabel(/^password/i).fill(user.password)
    await later.getByRole('button', { name: /log in/i }).click()
    await later.getByLabel('Authentication code', { exact: true }).fill(await app.nextCode(later))
    await later.getByRole('button', { name: /log in/i }).click()
    await expect(later).toHaveURL(/\/music$/, { timeout: 30_000 })

    await turnOff.click()
    const last = await confirmPassword(page, 'Turn off two-factor sign-in', user.password)
    await last.getByLabel('Authentication code', { exact: true }).fill(await app.nextCode(page))
    await last.getByRole('button', { name: 'Turn off', exact: true }).click()
    await expect(setUp).toBeVisible()
    await expect(last).toBeHidden()
  } finally {
    await run.close(testInfo)
  }
})
