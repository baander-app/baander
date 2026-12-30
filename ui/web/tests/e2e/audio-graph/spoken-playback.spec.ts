import { chromium, expect, firefox, test, webkit, type Browser, type Page } from '@playwright/test'
import { wave } from './fixture-bundle'
import { BookServer, launchFor, mp3Fixture, needsPlainHttp, openPlayer, startsSound, type Book } from './spoken-harness'
import type { BookFixture, HeardSound } from './spoken-fixture'

declare global { interface Window { book: BookFixture } }

const TONE = 440
/** `tone-4s.mp3` three times over: no Xing header, so no player can read its length from it. */
const MP3_SECONDS = 3 * 4.049

/** Three files of 4 seconds that the server calls `difference` seconds longer. */
const partsOf = (id: string, difference: number): Book => {
  const seconds = 4 + difference

  return {
    id,
    files: ['one', 'two', 'three'].map(part => ({ id: `${id}-${part}`, seconds, type: 'audio/wav', body: wave(4, TONE) })),
    chapters: ['One', 'Two', 'Three'].map((title, index) => ({ title, start: index * seconds, end: (index + 1) * seconds })),
  }
}

const books: Book[] = [
  partsOf('short', 0.01),
  partsOf('long', -0.01),
  {
    id: 'parts',
    files: ['one', 'two', 'three'].map(id => ({ id, seconds: 4, type: 'audio/wav', body: wave(4, TONE) })),
    chapters: [{ title: 'One', start: 0, end: 4 }, { title: 'Two', start: 4, end: 8 }, { title: 'Three', start: 8, end: 12 }],
  },
  {
    id: 'mp3',
    files: [{ id: 'mp3', seconds: MP3_SECONDS, type: 'audio/mpeg', body: Buffer.concat([mp3Fixture(), mp3Fixture(), mp3Fixture()]) }],
  },
]

const state = (page: Page) => page.evaluate(() => window.book.state())

/** The longest silence between the first and the last sound, in seconds. */
function longestSilence({ sampleRate, samples }: HeardSound): number {
  const isLoud = (sample: number) => Math.abs(sample) > 0.02
  const first = samples.findIndex(isLoud)
  const last = samples.findLastIndex(isLoud)
  let longest = 0
  let silent = 0
  for (const sample of samples.slice(first, last)) {
    silent = isLoud(sample) ? 0 : silent + 1
    longest = Math.max(longest, silent)
  }

  return longest / sampleRate
}

/** The pitch of a steady tone, from how often it crosses zero in one second. */
function pitch({ sampleRate, samples }: HeardSound): number {
  const from = samples.findIndex(sample => Math.abs(sample) > 0.02) + Math.round(sampleRate / 2)
  const second = samples.slice(from, from + sampleRate)

  return second.filter((sample, index) => index > 0 && sample >= 0 && second[index - 1] < 0).length
}

for (const engine of [chromium, firefox, webkit]) {
  test.describe(`a book in ${engine.name()}`, () => {
    let server: BookServer
    let browser: Browser
    let page: Page

    test.beforeAll(async () => {
      server = new BookServer(books)
      await server.start(!needsPlainHttp(engine))
      browser = await launchFor(engine, server)
    })

    test.beforeEach(async () => {
      page = await openPlayer(browser, server)
      test.skip(!await startsSound(page), 'This machine has no audio device, without which the browser starts no audio context.')
    })

    test.afterEach(async () => { await page.close() })

    test.afterAll(async () => {
      await browser?.close()
      await server.stop()
    })

    test('goes from file to file at its rate and pitch without a gap that a listener notices', async () => {
      await page.evaluate(async () => {
        await window.book.play('parts', 1)
        window.book.controls.setRate(1.5)
        window.book.record()
      })
      await expect.poll(async () => (await state(page)).position, { timeout: 12_000 }).toBeGreaterThan(9)
      const { elements, rate, observedState } = await state(page)
      const heard = await page.evaluate(() => window.book.heard())
      const silence = longestSilence(heard)
      test.info().annotations.push({ type: 'longest silence', description: `${Math.round(silence * 1000)} ms` })
      console.log(`${engine.name()}: longest silence between files ${Math.round(silence * 1000)} ms, pitch ${pitch(heard)} Hz`)

      expect(observedState).toBe('playing')
      expect(rate).toBe(1.5)
      expect(elements.filter(({ paused }) => !paused)).toEqual([{ file: 'three', paused: false, rate: 1.5, keepsPitch: true }])
      expect(silence).toBeLessThan(0.15)
      expect(Math.abs(pitch(heard) - TONE)).toBeLessThan(TONE * 0.05)
    })

    test('continues in the middle of a later file', async () => {
      const { position, elements } = await page.evaluate(async () => {
        await window.book.play('parts', 5.5)
        return window.book.state()
      })

      expect(position).toBeGreaterThanOrEqual(5.5)
      // Playwright's WebKit reports a time that is ahead of the sound by the 1.3 seconds it has buffered.
      expect(position).toBeLessThan(7)
      expect(elements.find(({ paused }) => !paused)?.file).toBe('two')
    })

    test('stops at the end of the chapter, also when the rate changes meanwhile', async () => {
      await page.evaluate(async () => {
        await window.book.play('parts', 5)
        window.book.controls.setSleep('chapter')
      })
      await expect.poll(async () => (await state(page)).position).toBeGreaterThan(5.5)
      await page.evaluate(() => window.book.controls.setRate(2))
      await expect.poll(async () => (await state(page)).observedState).toBe('paused')

      const { position, elements } = await state(page)
      expect(position).toBe(8)
      expect(elements.every(({ paused }) => paused)).toBe(true)
    })

    for (const [id, length] of [['short', 4.01], ['long', 3.99]] as const) {
      test(`ends with a skip to the end of files that are too ${id}, and does not begin them again`, async () => {
        await page.evaluate(async (book) => {
          await window.book.play(book, 9)
        }, id)
        await expect.poll(async () => (await state(page)).position).toBeGreaterThan(9.2)
        await page.evaluate(() => window.book.controls.skip(30))

        await expect.poll(async () => (await state(page)).observedState).toBe('stopped')
        expect((await state(page)).position).toBeCloseTo(3 * length, 6)
        const reports = await page.evaluate(() => window.book.reports)
        expect(reports.at(-1)).toEqual({ file: `${id}-three`, offsetMs: Math.round(length * 1000) })
        expect(reports.filter(({ offsetMs }) => offsetMs === 0)).toEqual([])
      })

      test(`goes on with the next chapter after the timer stopped at the end of a file that is too ${id}`, async () => {
        await page.evaluate(async (book) => {
          await window.book.play(book, 2.5)
          window.book.controls.setSleep('chapter')
        }, id)
        await expect.poll(async () => (await state(page)).observedState).toBe('paused')
        expect((await state(page)).position).toBeCloseTo(length, 6)
        await page.evaluate(() => window.book.controls.setPlaying(true))
        await expect.poll(async () => (await state(page)).position).toBeGreaterThan(length + 0.1)

        const { position, elements } = await state(page)
        expect(position).toBeLessThan(length + 3)
        expect(elements.filter(({ paused }) => !paused).map(({ file }) => file)).toEqual([`${id}-two`])
      })
    }

    test('plays an MP3 file without a length header to its end at 1.5 times', async () => {
      await page.evaluate(async () => {
        await window.book.play('mp3')
        window.book.controls.setRate(1.5)
      })
      const from = Date.now()
      await expect.poll(async () => (await state(page)).observedState, { timeout: 15_000 }).toBe('stopped')
      const seconds = (Date.now() - from) / 1000

      expect((await state(page)).position).toBeCloseTo(MP3_SECONDS, 1)
      expect(seconds).toBeGreaterThan(MP3_SECONDS / 1.5 - 1.5)
      expect(seconds).toBeLessThan(MP3_SECONDS / 1.5 + 2)
    })
  })
}
