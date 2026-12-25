import type { Locator } from '@playwright/test'
import { spaNavigate } from '../fixtures'
import {
  test, expect, catalogAlbum, catalogSong, catalogPlaylist, scriptAlbum, thaiSong, burmeseSong,
} from './fixtures'
import { setTheme } from '../helpers/theme-utils'
import { expectContained, expectNoPageOverflow, expectReadable } from './helpers'
import { expectInkInsideClip, NO_TRACKING_SCRIPTS } from '../typography/ink-bounds'

/**
 * Checks the script rules on every element in a surface whose own text holds Thai,
 * Burmese, Hangul or CJK characters: each must render with zero letter-spacing, and
 * the glyphs of that text must stay inside their nearest clipping box.
 */
async function expectScriptTextRules(surface: Locator, name: string) {
  await expect(surface).toBeVisible()
  const elements = await surface.evaluate((root, source) => {
    const pattern = new RegExp(source, 'u')
    return [root, ...root.querySelectorAll('*')].flatMap((element) => {
      const ownText = [...element.childNodes]
        .filter((node) => node.nodeType === Node.TEXT_NODE)
        .map((node) => node.textContent ?? '')
        .join('')
      return pattern.test(ownText)
        ? [{ text: ownText.trim(), letterSpacing: getComputedStyle(element).letterSpacing }]
        : []
    })
  }, NO_TRACKING_SCRIPTS.source)
  expect(elements.length, `${name} renders Thai, Burmese, Hangul or CJK text`).toBeGreaterThan(0)
  const tracked = elements.filter(({ letterSpacing }) => letterSpacing !== 'normal' && Number.parseFloat(letterSpacing) !== 0)
  expect(tracked, `${name} sets no letter-spacing on Thai, Burmese, Hangul or CJK text`).toEqual([])
  await expectInkInsideClip(surface, name, NO_TRACKING_SCRIPTS)
}

test.describe('footer radio player', () => {
  test.use({ serviceWorkers: 'block' })

  test('hides the context player until radio stops', async ({ populatedCatalog: page }) => {
    await page.setViewportSize({ width: 1280, height: 800 })
    const stream = new URL(`/api/stream/track?id=${catalogSong.publicId}`, page.url()).href
    const station = {
      publicId: 'stylingRadio000000001', name: 'Styling Radio', country: 'DK',
      language: 'Danish', genres: [], tags: [], logo: null,
      streams: [{ url: stream, format: 'wav', bitrate: 128, reliability: 1 }],
    }
    await page.route('**/api/radio/**', async (route) => {
      const path = new URL(route.request().url()).pathname
      if (path === '/api/radio/stations') return route.fulfill({ json: { data: [station] } })
      if (path.startsWith('/api/radio/session')) return route.fulfill({ json: { data: null } })
      return route.fulfill({ json: { data: [] } })
    })
    await spaNavigate(page)('/radio')
    await page.getByRole('tab', { name: 'Stations', exact: true }).click()
    await page.getByPlaceholder('Search stations...').fill(station.name)
    await expect(page.getByText('Nothing playing', { exact: true })).toBeVisible()
    await page.getByRole('button', { name: `Play ${station.name}`, exact: true }).click()
    await expect(page.getByRole('button', { name: 'Stop radio', exact: true })).toBeVisible()
    await expect(page.getByText('Nothing playing', { exact: true })).toHaveCount(0)
    await expect(page.getByRole('tab', { name: 'Queue', exact: true })).toBeVisible()
    await page.screenshot({ path: test.info().outputPath('radio-player-placement.png') })
    await page.getByRole('button', { name: 'Stop radio', exact: true }).click()
    await expect(page.getByText('Nothing playing', { exact: true })).toBeVisible()
  })
})

test.describe('footer volume handle', () => {
  test.use({ serviceWorkers: 'block' })

  for (const width of [390, 1280]) {
    test(`remains visible and draggable across themes at ${width}px`, async ({ populatedCatalog: page }) => {
      await page.setViewportSize({ width, height: 800 })
      await spaNavigate(page)(`/music/albums/${catalogAlbum.publicId}`)
      await page.getByRole('button', { name: 'Play', exact: true }).first().click()
      const volume = page.getByRole('slider', { name: 'Volume', exact: true }).first()
      await expect(volume).toBeVisible()
      await page.screenshot({ path: test.info().outputPath('volume-initial.png') })
      const handle = await volume.boundingBox()
      expect(Math.round(handle!.height)).toBeGreaterThanOrEqual(12)
      expect(Math.round(handle!.width)).toBeGreaterThanOrEqual(12)

      for (const mood of ['dark', 'warm', 'cool', 'balanced']) {
        await setTheme(page, mood, 'violet')
        await volume.focus()
        await page.keyboard.press('Home')
        await expect(volume).toHaveAttribute('aria-valuenow', '0')
        const start = (await volume.boundingBox())!
        await page.keyboard.press('End')
        await expect(volume).toHaveAttribute('aria-valuenow', '100')
        const end = (await volume.boundingBox())!
        expect(end.x - start.x).toBeGreaterThan(40)
        await page.mouse.move(end.x + end.width / 2, end.y + end.height / 2)
        await page.mouse.down()
        await page.mouse.move((start.x + end.x + end.width) / 2, end.y + end.height / 2, { steps: 5 })
        await page.mouse.up()
        // A volume change goes through the listening session; the slider shows it once the session
        // reports it back, so the value right after release can still be the previous one.
        const settled = () => volume.getAttribute('aria-valuenow').then(Number)
        await expect.poll(settled).toBeGreaterThan(35)
        await expect.poll(settled).toBeLessThan(65)
        await expectNoPageOverflow(page)
        await page.screenshot({ path: test.info().outputPath(`volume-${mood}.png`) })
      }
      const mute = page.getByRole('button', { name: 'Mute', exact: true }).first()
      await mute.click()
      await expect(volume).toHaveAttribute('aria-valuenow', '0')
      await volume.focus()
      await page.keyboard.press('ArrowRight')
      await expect(volume).toHaveAttribute('aria-valuenow', '1')
      await expect(mute).toBeVisible()
    })
  }
})

for (const width of [390, 768, 1280]) {
  test(`long catalog titles and sidebar controls fit at ${width}px`, async ({ populatedCatalog: page }) => {
    await page.setViewportSize({ width, height: 800 })
    await spaNavigate(page)(`/music/albums/${catalogAlbum.publicId}`)
    await expect(page).toHaveURL(`/music/albums/${catalogAlbum.publicId}`)
    const title = page.getByText(catalogAlbum.title, { exact: true }).first()
    const song = page.getByText(catalogSong.title, { exact: true }).first()
    await expect(title).toBeVisible()
    await expect(song).toBeVisible()
    await expectContained(title)
    await expectContained(page.getByRole('button', { name: 'Play', exact: true }).first())
    await expectNoPageOverflow(page)
    await page.screenshot({ path: test.info().outputPath(`populated-${width}.png`) })
  })
}

test.describe('local audio playback', () => {
  test.use({ serviceWorkers: 'block' })

  for (const width of [390, 768, 1280]) {
    test(`populated track menus and active playback remain readable at ${width}px`, async ({ populatedCatalog: page }) => {
      await page.setViewportSize({ width, height: 800 })
      await spaNavigate(page)(`/music/albums/${catalogAlbum.publicId}`)
      const song = page.getByText(catalogSong.title, { exact: true }).first()
      await expect(song).toBeVisible()
      await song.click({ button: 'right' })
      const menu = page.getByRole('menu')
      await expect(menu).toBeVisible()
      await menu.getByRole('menuitem').first().focus()
      await expectReadable(menu.getByRole('menuitem').first())
      await page.keyboard.press('Escape')

      await page.getByRole('button', { name: 'Play', exact: true }).first().click()
      const pause = page.getByRole('button', { name: 'Pause', exact: true }).first()
      await expect(pause).toBeVisible()
      await page.screenshot({ path: test.info().outputPath('player-placement.png') })
      await expect(page.getByRole('button', { name: 'Pause', exact: true })).toHaveCount(1)
      await expect(page.getByRole('slider', { name: 'Seek', exact: true })).toHaveCount(1)
      await expect(page.getByRole('tab', { name: 'Queue', exact: true })).toBeVisible()
      const seek = page.getByRole('slider', { name: 'Seek', exact: true }).first()
      await expect(seek).toBeVisible()
      const footer = page.getByRole('region', { name: 'Playback', exact: true })
      const display = footer.getByRole('group', { name: 'Now playing', exact: true })
      const controls = footer.getByRole('group', { name: 'Playback controls', exact: true })
      const displayBounds = (await display.boundingBox())!
      const controlsBounds = (await controls.boundingBox())!
      if (width >= 768) {
        expect(controlsBounds.x + controlsBounds.width).toBeLessThan(displayBounds.x)
      } else {
        expect(displayBounds.y + displayBounds.height).toBeLessThanOrEqual(controlsBounds.y)
      }
      expect((await footer.boundingBox())!.height).toBeLessThanOrEqual(width >= 768 ? 128 : 180)
      await expect.poll(async () => Number(await seek.getAttribute('aria-valuenow'))).toBeGreaterThan(0)
      const beforeSeek = Number(await seek.getAttribute('aria-valuenow'))
      await pause.focus()
      await page.keyboard.press('Shift+ArrowRight')
      await expect.poll(async () => Number(await seek.getAttribute('aria-valuenow'))).toBeGreaterThan(beforeSeek + 8)
      for (const mood of ['dark', 'warm', 'cool', 'balanced']) {
        await setTheme(page, mood, 'violet')
        await expectReadable(song)
        // The playing indicator sits in the song's row, beside the cell that holds its title.
        const indicator = song.locator('xpath=ancestor::*[.//*[local-name()="svg"]][1]').locator('svg').first()
        await expectReadable(indicator, 3)
        await expect(indicator).toHaveCSS('fill', await indicator.evaluate((element) => getComputedStyle(element).color))
        await expectReadable(pause, 3)
        await expectReadable(display.getByText(catalogSong.title, { exact: true }))
        await expectReadable(display.getByText('0:30', { exact: true }))
        const seekBounds = (await seek.boundingBox())!
        expect(seekBounds.x).toBeGreaterThan(displayBounds.x)
        expect(seekBounds.x + seekBounds.width).toBeLessThan(displayBounds.x + displayBounds.width)
        expect(Math.round(seekBounds.height)).toBeGreaterThanOrEqual(12)
        await expectContained(seek)
        await expectNoPageOverflow(page)
        if (mood === 'dark') {
          const surfaces = await footer.evaluate((element) => ({
            base: getComputedStyle(document.body).backgroundColor,
            footer: getComputedStyle(element).backgroundColor,
            display: getComputedStyle(element.querySelector('[aria-label="Now playing"]')!).backgroundColor,
          }))
          expect(surfaces.base).toBe('rgb(0, 0, 0)')
          expect(surfaces.footer).not.toBe(surfaces.base)
          expect(surfaces.display).not.toBe(surfaces.footer)
        }
        await footer.screenshot({ path: test.info().outputPath(`footer-${width}-${mood}.png`) })
      }
      if (width === 390 || width === 1280) await page.screenshot({ path: test.info().outputPath('active-playback.png') })
      const volume = page.getByRole('slider', { name: 'Volume', exact: true }).first()
      await expect(volume).toBeVisible()
      await volume.focus()
      await page.keyboard.press('Home')
      await expect(volume).toHaveAttribute('aria-valuenow', '0')
      await pause.click()
      await expect(page.getByRole('button', { name: 'Pause', exact: true })).toHaveCount(0)
      await expect(page.getByRole('slider', { name: 'Seek', exact: true })).toHaveCount(1)
      await seek.focus()
      await page.keyboard.press('Home')
      await expect(seek).toHaveAttribute('aria-valuenow', '0')
      await page.keyboard.press('ArrowRight')
      await expect(seek).toHaveAttribute('aria-valuenow', '1')
      const track = display.locator('[data-slot="slider"]')
      const trackBounds = (await track.boundingBox())!
      await page.mouse.click(trackBounds.x + trackBounds.width / 2, trackBounds.y + trackBounds.height / 2)
      await expect.poll(async () => Number(await seek.getAttribute('aria-valuenow'))).toBeGreaterThan(10)
      const thumbBounds = (await seek.boundingBox())!
      await page.mouse.move(thumbBounds.x + thumbBounds.width / 2, thumbBounds.y + thumbBounds.height / 2)
      await page.mouse.down()
      await page.mouse.move(trackBounds.x + trackBounds.width * 0.75, trackBounds.y + trackBounds.height / 2, { steps: 5 })
      await page.mouse.up()
      await expect.poll(async () => Number(await seek.getAttribute('aria-valuenow'))).toBeGreaterThan(18)
      const soughtTime = Number(await seek.getAttribute('aria-valuenow'))
      await footer.getByRole('button', { name: 'Play', exact: true }).click()
      await expect.poll(async () => Number(await seek.getAttribute('aria-valuenow'))).toBeGreaterThan(soughtTime + 1)
      await footer.getByRole('button', { name: 'Pause', exact: true }).click()
      await page.keyboard.press('q')
      await page.getByRole('tab', { name: 'Queue', exact: true }).click()
      await expect(page.getByText(catalogSong.title, { exact: true }).last()).toBeVisible()
      if (width < 1024) {
        await page.keyboard.press('Escape')
        await expect(page.getByRole('button', { name: 'Close context panel' })).toHaveCount(0)
      }
    })
  }
})

for (const width of [390, 768, 1280]) {
  test(`equalizer controls fit at ${width}px`, async ({ emptyCatalog: page }) => {
    await page.setViewportSize({ width, height: 800 })
    await spaNavigate(page)('/equalizer')
    const info = page.getByRole('button', { name: 'Toggle audio system info' })
    await expect(info).toBeVisible()
    for (const mood of ['dark', 'warm', 'cool', 'balanced']) {
      await setTheme(page, mood, 'violet')
      await expectContained(info)
      await expectReadable(info, 3)
      await expectNoPageOverflow(page)
    }
    if (width === 768) await page.screenshot({ path: test.info().outputPath('equalizer.png') })
  })
}

for (const width of [390, 768, 1280, 1920]) {
  test(`browsing routes across moods at ${width}px`, async ({ populatedCatalog: page }) => {
    test.setTimeout(120_000)
    await page.setViewportSize({ width, height: 900 })
    const routes = [
      { path: '/music', label: 'Home' },
      { path: '/music/albums', label: 'Albums' },
      { path: '/music/songs', label: 'Genre' },
      { path: '/music/playlists', label: 'Playlists' },
      { path: '/search?q=styling', label: 'Search' },
    ]
    for (const route of routes) {
      await spaNavigate(page)(route.path)
      const identity = page.getByText(route.label, { exact: true }).last()
      await expect(identity).toBeVisible()
      for (const mood of ['dark', 'warm', 'cool', 'balanced']) {
        await setTheme(page, mood, 'violet')
        await expectReadable(identity)
        await expectNoPageOverflow(page)
        if (width < 768) await page.getByRole('button', { name: 'Expand navigation' }).click()
        const search = page.getByPlaceholder('Search...', { exact: true })
        await expectContained(search)
        if (width < 768) await page.getByRole('button', { name: 'Collapse navigation' }).click()
      }
    }
    await setTheme(page, 'balanced', 'white')
    await expectReadable(page.getByRole('heading', { name: 'Search', exact: true }))
  })
}

for (const width of [390, 1280]) {
  test(`other media across moods at ${width}px`, async ({ emptyCatalog: page }) => {
    test.setTimeout(120_000)
    await page.setViewportSize({ width, height: 900 })
    for (const [route, title] of [
      ['/movies', 'Movies'], ['/tv', 'TV Shows'], ['/podcasts', 'Podcasts'],
      ['/concerts', 'Concerts'], ['/ebooks', 'Ebooks'],
    ]) {
      await spaNavigate(page)(route)
      const identity = page.getByRole('heading', { name: title, exact: true })
      await expect(identity).toBeVisible()
      for (const mood of ['dark', 'warm', 'cool', 'balanced']) {
        await setTheme(page, mood, 'violet')
        await expectReadable(identity)
        await expectNoPageOverflow(page)
      }
    }
  })
}

test('populated playlist preserves readable selection and long names', async ({ populatedCatalog: page }) => {
  await spaNavigate(page)('/music/playlists')
  const playlist = page.getByRole('link', { name: catalogPlaylist.name })
  await expectContained(playlist)
  await playlist.click()
  await expect(page.getByRole('heading', { name: catalogPlaylist.name })).toBeVisible()
  const song = page.getByText(catalogSong.title, { exact: true }).first()
  await expect(song).toBeVisible()
  for (const mood of ['dark', 'warm', 'cool', 'balanced']) {
    await setTheme(page, mood, 'violet')
    await expectReadable(song)
    await expectNoPageOverflow(page)
  }
})

test.describe('non-Latin catalog text', () => {
  test.use({ serviceWorkers: 'block' })

  test('renders without letter-spacing on every catalog and playback surface', async ({ populatedCatalog: page }) => {
    await page.setViewportSize({ width: 1280, height: 900 })
    const main = page.getByRole('main')

    await spaNavigate(page)(`/music/albums/${scriptAlbum.publicId}`)
    await expect(main.getByText(thaiSong.title, { exact: true })).toBeVisible()
    await expect(main.getByText(burmeseSong.title, { exact: true })).toBeVisible()
    await expectScriptTextRules(main, 'album page')

    await spaNavigate(page)('/music/browse')
    await page.getByRole('button', { name: 'List view', exact: true }).click()
    await expect(main.getByText(burmeseSong.title, { exact: true })).toBeVisible()
    await expectScriptTextRules(main, 'song list')

    await spaNavigate(page)('/music/songs')
    await expect(main.getByRole('option', { name: scriptAlbum.title })).toBeVisible()
    await expect(main.getByText(thaiSong.title, { exact: true })).toBeVisible()
    await expectScriptTextRules(main, 'column browser')

    await main.getByText(thaiSong.title, { exact: true }).click()
    // The sidebar is a complementary landmark too; the context panel is the one with tabs.
    const panel = page.getByRole('complementary').filter({ has: page.getByRole('tab', { name: 'Details' }) })
    await expect(panel.getByText(thaiSong.title, { exact: true })).toBeVisible()
    await expectScriptTextRules(panel, 'context panel')

    await spaNavigate(page)(`/music/albums/${scriptAlbum.publicId}`)
    await main.getByRole('button', { name: 'Play', exact: true }).first().click()
    const nowPlaying = page.getByRole('region', { name: 'Playback', exact: true })
      .getByRole('group', { name: 'Now playing', exact: true })
    await expect(nowPlaying.getByText(thaiSong.title, { exact: true })).toBeVisible()
    await expectScriptTextRules(nowPlaying, 'now-playing bar')
  })
})
