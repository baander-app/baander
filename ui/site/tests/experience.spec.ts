import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test as base, expect, type Page } from '@playwright/test';
import { openMenuPanel } from './site-menu';
import { hasLightFile, hasPhoneCrop, loadedPicture, picturesOn, requestedPictures } from './site-pictures';

const test = base.extend<{ localRequests: void }>({
  localRequests: [async ({ context, baseURL }, use) => {
    const outbound: string[] = [];
    await context.route('**/*', async (route) => {
      if (new URL(route.request().url()).origin !== new URL(baseURL!).origin) {
        outbound.push(route.request().url());
        await route.abort();
      } else await route.continue();
    });
    await use();
    expect(outbound).toEqual([]);
  }, { auto: true }],
});

const sitemap = readFileSync(fileURLToPath(new URL('../../../var/website/sitemap.xml', import.meta.url)), 'utf8');
const marketingPages = ['/', ...[...sitemap.matchAll(/<loc>https:\/\/baander\.app(\/features\/[^<]*)<\/loc>/g)].map((match) => match[1])];
const INSTALL_COMMAND = 'curl -fsSL https://baander.app/install.sh | bash';

for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
  test(`${viewport.width}px: the header has one size and nav position whether or not the appearance script has run`, async ({ page, browser, baseURL }) => {
    const geometry = (target: Page) => target.evaluate(() => ({
      header: document.querySelector('.site-header')!.getBoundingClientRect().height,
      navLeft: document.querySelector('.site-header nav')!.getBoundingClientRect().left,
      navTop: document.querySelector('.site-header nav')!.getBoundingClientRect().top,
    }));
    await page.setViewportSize(viewport);
    await page.goto('/');
    await expect(page.locator('html')).toHaveAttribute('data-theme', /./);
    const withScript = await geometry(page);
    const context = await browser.newContext({ javaScriptEnabled: false, baseURL, viewport });
    await context.route('**/*', (route) => new URL(route.request().url()).origin === new URL(baseURL!).origin ? route.continue() : route.abort());
    try {
      const plain = await context.newPage();
      await plain.goto('/');
      await expect(plain.locator('[data-appearance-toggle]')).toBeHidden();
      expect(await geometry(plain)).toEqual(withScript);
    } finally {
      await context.close();
    }
  });
}

test.describe('static homepage', () => {
  test.use({ javaScriptEnabled: false });
  for (const colorScheme of ['light', 'dark'] as const) {
    test(`${colorScheme}: without JavaScript every section and picture is readable and the install command can be selected`, async ({ page }) => {
      await page.emulateMedia({ colorScheme });
      await page.goto('/');
      await expect(page.locator('[data-appearance-toggle]')).toBeHidden();
      for (const section of await page.locator('main section').all()) {
        await expect(section.locator('h1, h2').first()).toBeVisible();
        await expect(section.locator('p').first()).toBeVisible();
      }
      const pictures = await picturesOn(page);
      expect(pictures.length).toBeGreaterThan(0);
      for (const picture of pictures) await loadedPicture(picture);
      const command = page.locator('[data-copy]');
      await expect(command.locator('code')).toHaveText(INSTALL_COMMAND);
      await expect(command.locator('code')).toBeVisible();
      await expect(command.getByRole('button')).toHaveCount(0);
    });
  }
});

for (const colorScheme of ['light', 'dark'] as const) {
  test(`${colorScheme} system preference follows changes until a persistent manual choice`, async ({ page }) => {
    await page.emulateMedia({ colorScheme });
    await page.goto('/');
    const initial = colorScheme === 'light' ? 'balanced' : 'dark';
    const opposite = colorScheme === 'light' ? 'dark' : 'light';
    const picture = page.locator('.hero-screenshot').getByRole('img');
    await expect(page.locator('html')).toHaveAttribute('data-theme', initial);
    await page.emulateMedia({ colorScheme: opposite });
    await expect(page.locator('html')).toHaveAttribute('data-theme', opposite === 'light' ? 'balanced' : 'dark');
    expect((await loadedPicture(picture)).appearance).toBe(opposite);
    await page.getByRole('button', { name: `Switch to ${colorScheme} mode` }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', initial);
    await page.emulateMedia({ colorScheme });
    await page.emulateMedia({ colorScheme: opposite });
    await expect(page.locator('html')).toHaveAttribute('data-theme', initial);
    expect((await loadedPicture(picture)).appearance).toBe(colorScheme);
    await (await openMenuPanel(page, 'Get started')).getByRole('link', { name: /^Operator manual/ }).click();
    await expect(page).toHaveURL(/\/docs\/operator-guide\/$/);
    await expect(page.locator('html')).toHaveAttribute('data-theme', initial);
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', initial);
    await expect(page.getByRole('button', { name: `Switch to ${opposite} mode` })).toBeVisible();
  });

  test(`390px ${colorScheme}: the header, every picture and the install command fit the viewport`, async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.emulateMedia({ colorScheme });
    await page.goto('/');
    const contained = async () => expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    await expect(page.getByRole('navigation', { name: 'Main navigation' })).toBeVisible();
    await contained();
    const pictures = await picturesOn(page);
    expect(pictures.length).toBeGreaterThan(0);
    for (const picture of pictures) {
      await loadedPicture(picture);
      const box = (await picture.boundingBox())!;
      expect(box.x).toBeGreaterThanOrEqual(0);
      expect(box.x + box.width).toBeLessThanOrEqual(390);
      await contained();
    }
    const command = page.locator('[data-copy]');
    await command.scrollIntoViewIfNeeded();
    expect(await command.locator('pre').evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);
    expect((await command.getByRole('button').boundingBox())!.height).toBeGreaterThanOrEqual(44);
    await contained();
  });
}

test('appearance choice still works for the page when storage is blocked', async ({ page }) => {
  await page.addInitScript(() => {
    Object.defineProperty(window, 'localStorage', { get() { throw new DOMException('Storage blocked', 'SecurityError'); } });
  });
  await page.emulateMedia({ colorScheme: 'light' });
  await page.goto('/');
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'balanced');
  await page.getByRole('button', { name: 'Switch to dark mode' }).click();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await page.emulateMedia({ colorScheme: 'dark' });
  await page.emulateMedia({ colorScheme: 'light' });
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await page.getByRole('button', { name: 'Switch to light mode' }).click();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'balanced');
});

test('a theme switch replaces the picture inside a frame that never changes size', async ({ page }) => {
  await page.emulateMedia({ colorScheme: 'dark', reducedMotion: 'no-preference' });
  await page.goto('/');
  const figure = page.locator('.hero-screenshot');
  const picture = figure.getByRole('img');
  const dark = await loadedPicture(picture);
  expect([dark.picture, dark.appearance]).toEqual(['library', 'dark']);
  for (const [name, appearance] of [['Switch to light mode', 'light'], ['Switch to dark mode', 'dark']] as const) {
    // The click and the frames after it are watched from one task, so no size in between is missed.
    const sizes = await page.evaluate(async (label) => {
      const image = document.querySelector<HTMLImageElement>('.hero-screenshot img')!;
      const seen = new Set<string>();
      const look = () => {
        const { width, height } = image.getBoundingClientRect();
        seen.add(`${width}x${height}, filter ${getComputedStyle(image).filter}`);
      };
      const before = image.currentSrc;
      look();
      document.querySelector<HTMLButtonElement>(`[aria-label="${label}"]`)!.click();
      const until = performance.now() + 5_000;
      while ((image.currentSrc === before || !image.complete) && performance.now() < until) {
        look();
        await new Promise(requestAnimationFrame);
      }
      look();
      return [...seen];
    }, name);
    expect(sizes).toEqual([expect.stringMatching(/, filter none$/)]);
    expect((await loadedPicture(picture)).appearance).toBe(appearance);
  }
});

test('reduced motion leaves nothing moving when the menu opens or the theme changes', async ({ page }) => {
  const animations = () => page.evaluate(() => {
    document.querySelector<HTMLButtonElement>('[data-appearance-toggle]')!.click();
    const panel = document.querySelector<HTMLDetailsElement>('details.menu-panel')!;
    panel.open = !panel.open;
    return document.getAnimations().length;
  });
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.goto('/');
  expect(await animations()).toBeGreaterThan(0);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await expect.poll(() => page.evaluate(() => document.getAnimations().length)).toBe(0);
  expect(await animations()).toBe(0);
});

test.describe('install command', () => {
  test('a click copies the command, says so and offers to copy again', async ({ page, context }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await page.clock.install();
    await page.goto('/');
    const block = page.locator('[data-copy]');
    const button = block.getByRole('button');
    await expect(button).toHaveAccessibleName('Copy the install command');
    await expect(button).toHaveText('Copy');
    await expect(block.getByRole('status')).toHaveText('');
    await button.click();
    await expect(button).toHaveText('Copied');
    await expect(button).toHaveAccessibleName('Copied the install command');
    await expect(block.getByRole('status')).toHaveText('The command is on the clipboard.');
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(INSTALL_COMMAND);
    await page.clock.fastForward(5_000);
    await expect(button).toHaveText('Copy');
    await expect(block.getByRole('status')).toHaveText('');
  });

  test('the keyboard reaches the button after the command and copies with Enter and with Space', async ({ page, context }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await page.goto('/');
    const button = page.locator('[data-copy]').getByRole('button');
    const last = page.locator('section[aria-labelledby="equalizer-title"]').getByRole('link').last();
    for (const key of ['Enter', 'Space']) {
      await page.evaluate(() => navigator.clipboard.writeText('something else'));
      await last.focus();
      await page.keyboard.press('Tab');
      await expect(button).toBeFocused();
      expect(await button.evaluate((element) => getComputedStyle(element).outlineStyle)).not.toBe('none');
      await page.keyboard.press(key);
      await expect.poll(() => page.evaluate(() => navigator.clipboard.readText()), key).toBe(INSTALL_COMMAND);
      await expect(button).toBeFocused();
    }
  });

  test('a browser that refuses the clipboard gets the command selected instead', async ({ page }) => {
    await page.addInitScript(() => {
      navigator.clipboard.writeText = () => Promise.reject(new DOMException('Write permission denied.', 'NotAllowedError'));
    });
    await page.goto('/');
    const block = page.locator('[data-copy]');
    await block.getByRole('button').click();
    await expect(block.getByRole('status')).toHaveText('The browser did not allow copying. The command is selected.');
    expect(await page.evaluate(() => getSelection()!.toString())).toBe(INSTALL_COMMAND);
  });

  test('a browser without a clipboard shows the command and no button', async ({ page }) => {
    await page.addInitScript(() => Object.defineProperty(navigator, 'clipboard', { value: undefined }));
    await page.goto('/');
    await page.waitForLoadState('load');
    await expect(page.locator('[data-copy] code')).toHaveText(INSTALL_COMMAND);
    await expect(page.locator('[data-copy]').getByRole('button')).toHaveCount(0);
  });
});

// Playwright switches the browser's cache off while it intercepts requests, which would show files
// as requested again that a visitor has already. The suite's browser reaches no other host anyway.
base.describe('picture files', () => {
  /** Opens a page, scrolls past every picture and returns the picture on the page's first view. */
  async function seeEveryPicture(page: Page, path: string): Promise<string | null> {
    await page.goto(path);
    const pictures = await picturesOn(page);
    const eager = page.locator('main .app-screenshot img:not([loading="lazy"])');
    const opening = await eager.count() === 0 ? null : (await loadedPicture(eager)).picture;
    for (const picture of pictures) await loadedPicture(picture);
    await page.waitForLoadState('networkidle');
    return opening;
  }

  for (const colorScheme of ['dark', 'light'] as const) {
    base(`${colorScheme}: a visitor who chose no appearance asks for one file of each picture, in the system's appearance`, async ({ page }) => {
      base.slow();
      await page.emulateMedia({ colorScheme });
      for (const path of marketingPages) {
        const requested = requestedPictures(page);
        await seeEveryPicture(page, path);
        for (const { picture, appearance } of requested) expect(appearance, `${path}: ${picture}`).toBe(hasLightFile(picture) ? colorScheme : 'dark');
        const names = requested.map(({ picture }) => picture);
        expect(names, path).toEqual([...new Set(names)]);
        expect(names.length, path).toBe(new Set(await page.locator('main .app-screenshot img').evaluateAll((images) => images.map((image) => image.getAttribute('src')))).size);
        page.removeAllListeners('request');
      }
    });

    base(`${colorScheme} chosen against the system: only the opening picture may be asked for in both appearances`, async ({ page }) => {
      base.slow();
      const system = colorScheme === 'dark' ? 'light' : 'dark';
      await page.emulateMedia({ colorScheme: system });
      await page.goto('/licensing/');
      await page.getByRole('button', { name: `Switch to ${colorScheme} mode` }).click();
      for (const path of marketingPages) {
        const requested = requestedPictures(page);
        const opening = await seeEveryPicture(page, path);
        const wrong = requested.filter(({ picture, appearance }) => hasLightFile(picture) && appearance !== colorScheme);
        expect(wrong.map(({ picture }) => picture).filter((picture) => picture !== opening), path).toEqual([]);
        const files = requested.map(({ file }) => file);
        expect(files, path).toEqual([...new Set(files)]);
        page.removeAllListeners('request');
      }
    });
  }

  base('a click on the switch asks for the other appearance once, and going back asks for nothing', async ({ page }) => {
    await page.emulateMedia({ colorScheme: 'dark' });
    const requested = requestedPictures(page);
    await seeEveryPicture(page, '/');
    const dark = requested.splice(0).map(({ file }) => file);
    expect(dark.length).toBeGreaterThan(1);
    const pictures = await picturesOn(page);
    const settled = async () => {
      for (const picture of pictures) await loadedPicture(picture);
      await page.waitForLoadState('networkidle');
      return requested.splice(0).map(({ file }) => file);
    };
    await page.getByRole('button', { name: 'Switch to light mode' }).click();
    const light = await settled();
    expect(light.map((file) => file.replace('-light', '')).sort()).toEqual([...dark].sort());
    expect(light.every((file) => file.includes('-light'))).toBe(true);
    await page.getByRole('button', { name: 'Switch to dark mode' }).click();
    expect(await settled()).toEqual([]);
    await page.getByRole('button', { name: 'Switch to light mode' }).click();
    expect(await settled()).toEqual([]);
  });

  for (const { width, height, deviceScaleFactor } of [
    { width: 390, height: 844, deviceScaleFactor: 2 }, { width: 820, height: 1180, deviceScaleFactor: 2 },
    { width: 1440, height: 900, deviceScaleFactor: 1 }, { width: 1440, height: 900, deviceScaleFactor: 2 },
  ]) {
    base.describe(`${width}px at device ratio ${deviceScaleFactor}`, () => {
      base.use({ viewport: { width, height }, deviceScaleFactor });

      base('each picture arrives in a file near the size it is shown at', async ({ page }) => {
        base.slow();
        for (const path of marketingPages) {
          await page.goto(path);
          for (const picture of await picturesOn(page)) {
            const { file } = await loadedPicture(picture);
            const { chosen, offered, shown } = await picture.evaluate((image: HTMLImageElement) => {
              const lists = [...image.closest('picture')!.querySelectorAll<HTMLImageElement | HTMLSourceElement>('source, img')]
                .map(({ srcset }) => srcset.split(', ').map((entry) => entry.trim().split(' ')).map(([address, pixels]) => ({ address, pixels: parseInt(pixels, 10) })));
              const loaded = new URL(image.currentSrc).pathname;
              const list = lists.find((candidates) => candidates.some(({ address }) => address === loaded))!;
              return {
                chosen: list.find(({ address }) => address === loaded)!.pixels,
                offered: list.map(({ pixels }) => pixels),
                shown: (image.getBoundingClientRect().width - 2) * devicePixelRatio,
              };
            });
            const enough = offered.filter((pixels) => pixels >= Math.floor(shown));
            const wanted = enough.length > 0 ? Math.min(...enough) : Math.max(...offered);
            expect(chosen, `${path}: ${file} is shown ${shown} device pixels wide`).toBeLessThanOrEqual(wanted);
            // Chromium takes the smaller of two files up to the geometric mean of their densities.
            expect(chosen, `${path}: ${file} is shown ${shown} device pixels wide`).toBeGreaterThanOrEqual(wanted * (deviceScaleFactor === 1 ? 1 : 0.5));
          }
        }
      });
    });
  }

  base.describe('on a phone', () => {
    base.use({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2 });

    base('the first picture of the homepage is the small file or the crop for phones', async ({ page }) => {
      const requested = requestedPictures(page);
      await page.goto('/');
      const opening = await loadedPicture(page.locator('.hero-screenshot').getByRole('img'));
      expect(opening.file).toBe(hasPhoneCrop(opening.picture) ? `${opening.picture}-phone${opening.appearance === 'light' ? '-light' : ''}.webp` : `${opening.picture}${opening.appearance === 'light' ? '-light' : ''}-half.webp`);
      expect(requested.filter(({ picture }) => picture === opening.picture)).toHaveLength(1);
    });
  });
});
