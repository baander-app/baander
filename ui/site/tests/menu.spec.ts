import { test as base, expect, type Page } from '@playwright/test';
import { openMenuPanel } from './site-menu';
import { loadedPicture, requestedPictures } from './site-pictures';

const test = base.extend<{ localRequests: void }>({
  localRequests: [async ({ context, baseURL }, use) => {
    const outbound: string[] = [];
    await context.route('**/*', async (route) => {
      if (new URL(route.request().url()).origin !== new URL(baseURL!).origin) {
        outbound.push(route.request().url());
        await route.abort();
      } else {
        await route.continue();
      }
    });
    await use();
    expect(outbound, 'The menu must work without external services').toEqual([]);
  }, { auto: true }],
});

const navigation = (page: Page) => page.getByRole('navigation', { name: 'Main navigation' });
const panel = (page: Page, title: string) => navigation(page).locator('details.menu-panel')
  .filter({ has: page.locator(':scope > summary', { hasText: title }) });
const noHorizontalScroll = async (page: Page) =>
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);

/** Every kind of page the site publishes, one of each. */
const pageKinds = ['/', '/features/', '/features/equalizer/', '/docs/operator-guide/getting-started/installation/', '/docs/operator-guide/', '/deploy/', '/concepts/', '/bac/', '/typography/', '/design-system/color/', '/not-a-public-page/'];
const INSTALLATION = '/docs/operator-guide/getting-started/installation/#one-command-install';
const install = (page: Page) => page.getByRole('banner').locator('.header-install');

test.describe('desktop panels', () => {
  test.use({ viewport: { width: 1440, height: 900 } });

  test('Enter and Space open and close a panel from its title, and Tab, the arrows and Escape lead in and out', async ({ page }) => {
    await page.goto('/');
    const started = panel(page, 'Get started');
    const title = started.locator(':scope > summary');
    await page.getByRole('link', { name: 'Bånder home' }).focus();
    await page.keyboard.press('Tab');
    await expect(panel(page, 'Features').locator(':scope > summary')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(title).toBeFocused();
    for (const key of ['Enter', 'Space']) {
      await page.keyboard.press(key);
      await expect(started, key).toHaveAttribute('open', '');
      await expect(title, key).toBeFocused();
      await page.keyboard.press(key);
      await expect(started, key).not.toHaveAttribute('open');
      await expect(title, key).toBeFocused();
    }
    await page.keyboard.press('Enter');
    await page.keyboard.press('Tab');
    await expect(started.getByRole('link', { name: 'Install', exact: true })).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(started).not.toHaveAttribute('open');
    await expect(title).toBeFocused();

    await page.keyboard.press('ArrowDown');
    await expect(started).toHaveAttribute('open', '');
    await expect(started.getByRole('link', { name: 'Install', exact: true })).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await expect(started.getByRole('link', { name: 'What you need', exact: true })).toBeFocused();
    await page.keyboard.press('ArrowUp');
    await page.keyboard.press('ArrowUp');
    await expect(title).toBeFocused();
    await expect(started).toHaveAttribute('open', '');
  });

  test('focus leaving a panel, an outside click and the other panel each close it', async ({ page }) => {
    await page.goto('/');
    const features = panel(page, 'Features');
    const started = panel(page, 'Get started');
    await features.locator(':scope > summary').click();
    await expect(features).toHaveAttribute('open', '');
    await page.getByRole('link', { name: 'Bånder home' }).focus();
    await expect(features).not.toHaveAttribute('open');

    await features.locator(':scope > summary').click();
    await page.mouse.click(40, 700);
    await expect(features).not.toHaveAttribute('open');

    await started.locator(':scope > summary').click();
    await expect(started).toHaveAttribute('open', '');
    await features.locator(':scope > summary').click();
    await expect(features).toHaveAttribute('open', '');
    await expect(started).not.toHaveAttribute('open');
  });

  test('opening a panel moves nothing on the page', async ({ page }) => {
    await page.goto('/docs/operator-guide/');
    const layout = () => page.evaluate(() => ['.site-header', '.site-header nav', 'main'].map((selector) => {
      const box = document.querySelector(selector)!.getBoundingClientRect();
      return [box.x, box.y, box.width, box.height];
    }));
    const before = await layout();
    // Opened from a script, so the Layout Instability API counts any shift it causes as unexpected.
    const shifts = await page.evaluate(async () => {
      const recorded: number[] = [];
      new PerformanceObserver((list) => list.getEntries().forEach((entry) => recorded.push((entry as PerformanceEntry & { value: number }).value)))
        .observe({ type: 'layout-shift' });
      document.querySelector<HTMLDetailsElement>('details.menu-panel')!.open = true;
      await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
      return recorded;
    });
    await expect(panel(page, 'Features').getByRole('link', { name: 'All features', exact: true })).toBeVisible();
    expect(shifts).toEqual([]);
    expect(await layout()).toEqual(before);
  });

  test('a panel keeps its distance to the header while the page scrolls, and a wheel over it moves the page in no browser', async ({ page }) => {
    await page.goto('/features/movies/');
    for (const title of ['Features', 'Get started'] as const) {
      const body = (await openMenuPanel(page, title)).locator('.menu-panel-body');
      const gap = () => body.evaluate((element) => element.getBoundingClientRect().top - document.querySelector('.site-header')!.getBoundingClientRect().bottom);
      for (const place of [0, 12, 900]) {
        await page.evaluate((top) => scrollTo(0, top), place);
        expect(await gap(), `${title} at ${place}`).toBeCloseTo(8, 0);
      }
      await body.hover();
      for (const step of [600, -600]) {
        await page.mouse.wheel(0, step);
        // The wheel is answered in a later task, so a page that moved has done so by then.
        await page.waitForTimeout(150);
        expect(await page.evaluate(() => scrollY), title).toBe(900);
      }
    }
  });

  test('the menu marks the current page, its section and the panel that holds it', async ({ page }) => {
    await page.goto('/docs/developer-guide/testing/');
    await expect(panel(page, 'Get started').locator(':scope > summary')).toHaveAttribute('aria-current', 'true');
    await expect(panel(page, 'Features').locator(':scope > summary')).not.toHaveAttribute('aria-current');
    const started = await openMenuPanel(page, 'Get started');
    await expect(started.getByRole('link', { name: 'Developer guide', exact: true })).toHaveAttribute('aria-current', 'true');
    await expect(started.getByRole('link', { name: 'Operator manual', exact: true })).not.toHaveAttribute('aria-current');

    await page.goto('/features/player/');
    await expect(panel(page, 'Features').locator(':scope > summary')).toHaveAttribute('aria-current', 'true');
    await expect(panel(page, 'Get started').locator(':scope > summary')).not.toHaveAttribute('aria-current');
    const features = await openMenuPanel(page, 'Features');
    await expect(features.getByRole('link', { name: 'Player', exact: true })).toHaveAttribute('aria-current', 'page');
    await expect(features.getByRole('link', { name: 'All features', exact: true })).toHaveAttribute('aria-current', 'true');
    await expect(features.getByRole('link', { name: 'Equalizer', exact: true })).not.toHaveAttribute('aria-current');

    await page.goto('/bac/');
    await expect((await openMenuPanel(page, 'Get started')).getByRole('link', { name: 'Audio Core', exact: true }))
      .toHaveAttribute('aria-current', 'page');
  });

  test('every page of the sitemap but the homepage has an entry that stands for it', async ({ page }) => {
    test.slow();
    await page.goto('/sitemap.xml');
    const paths = [...(await page.content()).matchAll(/https:\/\/baander\.app(\/[^<\s]*)/g)].map((match) => match[1]).filter((path) => path !== '/');
    expect(paths.length).toBeGreaterThan(300);
    await page.goto('/');
    const unmarked = await page.evaluate(async (addresses) => {
      const missing: string[] = [];
      for (const address of addresses) {
        const parsed = new DOMParser().parseFromString(await (await fetch(address)).text(), 'text/html');
        const marked = ['.menu-panel', '.menu-phone'].every((menu) => parsed.querySelector(`${menu} .menu-entry a[aria-current]`));
        const title = parsed.querySelector('.menu-panel > summary[aria-current="true"]');
        if (!marked || !title || parsed.querySelector('.menu-phone > summary[aria-current]')) missing.push(address);
      }
      return missing;
    }, paths);
    expect(unmarked).toEqual([]);
  });

  test('Features lists the pages under the linked groups of the overview, Get started two named groups, and every entry has a line', async ({ page }) => {
    await page.goto('/features/');
    const groups = await page.locator('.feature-group').evaluateAll((sections) => sections.map((section) => ({
      title: section.querySelector('h2')!.textContent!,
      place: `/features/#${section.id}`,
      pages: [...section.querySelectorAll('.rows a')].map((link) => link.getAttribute('href')),
    })));
    const features = await openMenuPanel(page, 'Features');
    const listed = await features.locator('.menu-group').evaluateAll((elements) => elements.map((element) => ({
      title: element.querySelector('.menu-group-title')!.textContent!,
      place: element.querySelector('.menu-group-title a')!.getAttribute('href'),
      pages: [...element.querySelectorAll('.menu-entry a')].map((link) => link.getAttribute('href')),
    })));
    expect(listed).toEqual(groups);
    for (const { title } of groups) await expect(features.getByRole('list', { name: title, exact: true })).toBeVisible();
    await expect(features.locator('.menu-overview')).toContainText('Also TV series, radio, lyrics, music apps');
    await features.getByRole('link', { name: 'Running it', exact: true }).click();
    await expect(features).not.toHaveAttribute('open');
    await expect(page.locator('#running-title')).toBeInViewport({ ratio: 1 });

    const started = await openMenuPanel(page, 'Get started');
    await expect(started.getByRole('list', { name: 'Set up', exact: true }).getByRole('link'))
      .toHaveText(['Install', 'What you need', 'Try it beside your server', 'Connect a phone or TV', 'Invited to a server']);
    await expect(started.getByRole('list', { name: 'Manuals and code', exact: true }).getByRole('link'))
      .toHaveText(['Operator manual', 'Developer guide', 'Contribute', 'Audio Core', /^Source code/]);
    for (const line of await page.locator('.menu-panel .menu-entry-line').all()) expect(await line.textContent()).toMatch(/\S/);
  });

  test('every entry and its line fit on one line each at desktop sizes, nothing scrolls, and no panel says that it goes on', async ({ page }) => {
    for (const font of ['Geist', 'fallback']) {
      if (font === 'fallback') await page.route('**/*.woff2', (route) => route.abort());
      for (const viewport of [{ width: 1440, height: 900 }, { width: 1366, height: 650 }, { width: 1024, height: 768 }]) {
        await page.setViewportSize(viewport);
        await page.goto('/');
        for (const title of ['Features', 'Get started'] as const) {
          const place = `${title}, ${viewport.width}px, ${font}`;
          const body = (await openMenuPanel(page, title)).locator('.menu-panel-body');
          const size = await body.evaluate((element) => ({ client: element.clientHeight, scroll: element.scrollHeight }));
          expect(size.scroll, place).toBe(size.client);
          const texts = await body.locator('.menu-entry a, .menu-entry-line, .menu-group-title').evaluateAll((elements) => elements.map((element) => {
            const range = document.createRange();
            range.selectNodeContents(element.querySelector('a') ?? element);
            const lines = new Set([...range.getClientRects()].filter((box) => box.width > 20).map((box) => Math.round(box.bottom)));
            return { text: element.textContent!.trim(), lines: lines.size, cut: element.scrollWidth > element.clientWidth };
          }));
          for (const text of texts) expect(text, place).toEqual({ text: text.text, lines: 1, cut: false });
          for (const link of await body.getByRole('link').all()) await expect(link).toBeInViewport({ ratio: 1 });
          await expect(body.locator('.menu-more')).toBeHidden();
          await noHorizontalScroll(page);
        }
      }
    }
  });

  test('an open panel has a boundary that stands out from the page in both themes', async ({ page }) => {
    for (const colorScheme of ['dark', 'light'] as const) {
      await page.emulateMedia({ colorScheme });
      await page.goto('/features/');
      const body = (await openMenuPanel(page, 'Features')).locator('.menu-panel-body');
      const contrast = await body.evaluate((element) => {
        const luminance = (color: string) => color.match(/[\d.]+/g)!.slice(0, 3).map(Number)
          .map((channel) => channel / 255)
          .map((channel) => (channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4))
          .reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);
        const [one, two] = [getComputedStyle(element).borderTopColor, getComputedStyle(document.body).backgroundColor].map(luminance);
        return (Math.max(one, two) + 0.05) / (Math.min(one, two) + 0.05);
      });
      expect(contrast, colorScheme).toBeGreaterThanOrEqual(3);
    }
  });

  test('an entry looks different at rest, under the pointer, pressed and as the current page, and stays readable, in both themes', async ({ page }) => {
    for (const colorScheme of ['dark', 'light'] as const) {
      await page.emulateMedia({ colorScheme });
      await page.goto('/features/player/');
      const features = await openMenuPanel(page, 'Features');
      const entry = (name: string) => features.locator('.menu-entry').filter({ has: page.getByRole('link', { name, exact: true }) });
      const look = async (name: string, state: string) => {
        const { fill, contrast } = await entry(name).evaluate((element) => {
          // A canvas turns every notation of a color into the channels that reach the screen.
          const context = document.createElement('canvas').getContext('2d', { willReadFrequently: true })!;
          const luminance = (color: string) => {
            context.clearRect(0, 0, 1, 1);
            context.fillStyle = color;
            context.fillRect(0, 0, 1, 1);
            return [...context.getImageData(0, 0, 1, 1).data].slice(0, 3).map((channel) => channel / 255)
              .map((channel) => (channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4))
              .reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);
          };
          const own = getComputedStyle(element).backgroundColor;
          const behind = luminance(own === 'rgba(0, 0, 0, 0)' ? getComputedStyle(element.closest('.menu-panel-body')!).backgroundColor : own);
          return {
            fill: own,
            contrast: Math.min(...[...element.children].map((text) => luminance(getComputedStyle(text).color))
              .map((text) => (Math.max(text, behind) + 0.05) / (Math.min(text, behind) + 0.05))),
          };
        });
        expect(contrast, `${colorScheme}: ${name}, ${state}`).toBeGreaterThanOrEqual(4.5);
        return fill;
      };
      const fills = [await look('Equalizer', 'at rest'), await look('Player', 'current')];
      await look('All features', 'the section');
      for (const name of ['All features', 'Player', 'Equalizer']) {
        await entry(name).hover();
        const hover = await look(name, 'under the pointer');
        if (name === 'Equalizer') fills.push(hover);
      }
      await page.mouse.down();
      fills.push(await look('Equalizer', 'pressed'));
      await page.mouse.move(5, 895);
      await page.mouse.up();
      expect(new Set(fills).size, `${colorScheme}: ${fills.join(', ')}`).toBe(4);
    }
  });

  test('the keyboard focus surrounds the whole entry, its line included, and lies inside a title with its round corners', async ({ page }) => {
    await page.goto('/');
    const started = await openMenuPanel(page, 'Get started');
    await page.keyboard.press('Tab');
    const entry = started.locator('.menu-entry').first();
    await expect(entry.getByRole('link')).toBeFocused();
    const ring = await entry.evaluate((element) => {
      const link = element.querySelector('a')!;
      const mark = getComputedStyle(link, '::after');
      const box = element.getBoundingClientRect();
      return { link: getComputedStyle(link).outlineStyle, mark: mark.outlineStyle, size: [parseFloat(mark.width), parseFloat(mark.height)], entry: [box.width, box.height] };
    });
    expect(ring.link).toBe('none');
    expect(ring.mark).toBe('solid');
    expect(ring.size[0]).toBeCloseTo(ring.entry[0], 0);
    expect(ring.size[1]).toBeCloseTo(ring.entry[1], 0);
    await page.keyboard.press('Shift+Tab');
    const title = started.locator(':scope > summary');
    await expect(title).toBeFocused();
    await expect(title).toHaveCSS('outline-style', 'solid');
    await expect(title).toHaveCSS('outline-offset', '-2px');
    await expect(title).toHaveCSS('border-radius', '8px');
  });

  for (const width of [641, 760, 820]) {
    test(`at ${width}px both panels open inside the viewport in two columns without the picture`, async ({ page }) => {
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/');
      for (const title of ['Features', 'Get started'] as const) {
        const disclosure = await openMenuPanel(page, title);
        const box = (await disclosure.locator('.menu-panel-body').boundingBox())!;
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
        expect(new Set(await disclosure.locator('.menu-groups .menu-entry').evaluateAll((entries) => entries.map((entry) => Math.round(entry.getBoundingClientRect().left)))).size).toBe(2);
        await noHorizontalScroll(page);
      }
      await expect(page.locator('.menu-picture')).toBeHidden();
      await expect(panel(page, 'Get started').getByRole('link', { name: 'Source code' })).toHaveAttribute('href', 'https://github.com/baander-app/baander');
    });
  }

  for (const colorScheme of ['dark', 'light'] as const) {
    test(`${colorScheme}: the picture is asked for once, when Features opens, in the appearance of the page, and its place is reserved`, async ({ page }) => {
      await page.emulateMedia({ colorScheme });
      // The page has pictures of its own, so the menu's is told apart by its name.
      const requested = requestedPictures(page);
      const ofMenu = () => requested.filter(({ picture }) => picture === 'library-albums').map(({ appearance }) => appearance);
      await page.goto('/licensing/');
      await openMenuPanel(page, 'Get started');
      await page.waitForLoadState('networkidle');
      expect(ofMenu()).toEqual([]);
      const held: (() => void)[] = [];
      await page.route('**/screenshots/**', async (route) => {
        await new Promise<void>((release) => held.push(release));
        await route.continue();
      });
      const features = await openMenuPanel(page, 'Features');
      const size = async () => (await features.locator('.menu-panel-body').boundingBox())!;
      const before = await size();
      await expect.poll(ofMenu).toEqual([colorScheme]);
      await expect.poll(() => held.length).toBe(1);
      held[0]();
      const picture = features.getByRole('img');
      await loadedPicture(picture);
      expect(await size()).toEqual(before);
      expect((await picture.boundingBox())!.width).toBeGreaterThan(280);
      expect(ofMenu()).toEqual([colorScheme]);
    });
  }
});

test.describe('in forced colours', () => {
  test.use({ viewport: { width: 1440, height: 900 }, forcedColors: 'active' });

  test('the current entry, the pointer and Install keep a mark of their own', async ({ page }) => {
    await page.goto('/features/player/');
    await expect(install(page)).toHaveCSS('border-top-style', 'solid');
    const features = await openMenuPanel(page, 'Features');
    const look = (name: string) => features.locator('.menu-entry').filter({ has: page.getByRole('link', { name, exact: true }) })
      .evaluate((element) => {
        const { borderLeftWidth, outlineStyle } = getComputedStyle(element);
        return `${borderLeftWidth} ${outlineStyle}`;
      });
    const rest = await look('Equalizer');
    const current = await look('Player');
    await features.getByRole('link', { name: 'Equalizer', exact: true }).hover();
    expect(new Set([rest, current, await look('Equalizer')]).size).toBe(3);
  });
});

test.describe('without JavaScript', () => {
  test.use({ javaScriptEnabled: false, viewport: { width: 1440, height: 900 } });

  test('both panels open and close by click and every entry link is reachable', async ({ page }) => {
    await page.goto('/');
    const features = panel(page, 'Features');
    const started = panel(page, 'Get started');
    for (const disclosure of [features, started]) {
      await disclosure.locator(':scope > summary').click();
      await expect(disclosure).toHaveAttribute('open', '');
      const links = disclosure.locator('.menu-panel-body a');
      expect(await links.count()).toBeGreaterThan(0);
      for (const link of await links.all()) {
        await expect(link).toBeVisible();
        await expect(link).toHaveAttribute('href', /^(\/|https:\/\/github\.com\/baander-app\/baander$)/);
      }
    }
    await expect(features).not.toHaveAttribute('open');
    await started.locator(':scope > summary').click();
    await expect(started).not.toHaveAttribute('open');
    await expect(page.getByRole('button', { name: 'Search' })).toHaveCount(0);
    await expect(install(page)).toBeVisible();
  });

  test('a panel that is cut says that it goes on, and one that fits does not', async ({ page }) => {
    /** What a visitor sees at a panel's lower edge: the note, or something that covers it. */
    const note = (menu: string) => page.locator(`${menu} .menu-more`).evaluate((element) => {
      const { left, width, bottom } = element.getBoundingClientRect();
      const body = element.parentElement!.getBoundingClientRect();
      return document.elementsFromPoint(left + width / 2, Math.min(bottom, body.bottom) - 22)[0] === element;
    });
    await page.goto('/');
    await panel(page, 'Features').locator(':scope > summary').click();
    expect(await note('.menu-panel[open]')).toBe(false);
    await page.setViewportSize({ width: 390, height: 500 });
    await page.locator('.menu-phone > summary').click();
    expect(await note('.menu-phone')).toBe(true);
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await note('.menu-phone')).toBe(false);
    await page.locator('.menu-fold summary').first().click();
    await expect(page.locator('.menu-phone').getByRole('link', { name: 'Equalizer', exact: true })).toBeVisible();
  });
});

test.describe('the phone menu', () => {
  test.use({ viewport: { width: 390, height: 844 } });

  test('it fits the window while its seven folds are closed, and shows the answer to an invitation between Features and Get started', async ({ page }) => {
    await page.emulateMedia({ colorScheme: 'dark' });
    await page.goto('/');
    await page.locator('.menu-phone > summary').click();
    const menu = page.locator('.menu-phone');
    const body = menu.locator('.menu-panel-body');
    await expect(menu.locator('.menu-fold')).toHaveCount(7);
    await expect(menu.locator('.menu-fold[open]')).toHaveCount(0);
    expect(await body.evaluate((element) => element.scrollHeight - element.clientHeight)).toBe(0);
    await expect(body.locator('.menu-more')).toBeHidden();
    const rows = body.locator('.menu-section-title, .menu-fold > summary, .menu-entry a, button').filter({ visible: true });
    await expect(rows).toHaveText([
      'Features', 'Listening', 'Watching and reading', 'Together', 'On your devices', 'Running it', 'All features',
      'Invited to a server', 'Get started', 'Set up', 'Manuals and code', 'Switch to light mode',
    ]);
    for (const row of await rows.all()) await expect(row).toBeInViewport({ ratio: 1 });
    await expect(menu.getByRole('heading')).toHaveText(['Features', 'Get started']);
  });

  test('a fold shows its entries with their lines, and Get started has no second Install and the only link to the source', async ({ page }) => {
    await page.goto('/');
    const menu = await openMenuPanel(page, 'Get started');
    await expect(menu.getByRole('list', { name: 'Set up', exact: true }).getByRole('link'))
      .toHaveText(['What you need', 'Try it beside your server', 'Connect a phone or TV']);
    await expect(menu.getByRole('list', { name: 'Manuals and code', exact: true }).getByRole('link'))
      .toHaveText(['Operator manual', 'Developer guide', 'Contribute', 'Audio Core', /^Source code/]);
    await expect(menu.getByRole('link', { name: 'Source code' })).toHaveCount(1);
    for (const entry of await menu.locator('.menu-entry').filter({ visible: true }).all()) await expect(entry.locator('.menu-entry-line')).toBeVisible();
  });

  test('the fold with the current page is open, its entry is in view, and the title carries no mark', async ({ page }) => {
    for (const [height, path, fold, entry] of [
      [844, '/features/movies/', 'Watching and reading', 'Movies'],
      [500, '/features/console/', 'Running it', 'Command line'],
      [500, '/docs/developer-guide/contributing/contributing/', 'Manuals and code', 'Contribute'],
      [844, '/design-system/color/', 'Manuals and code', 'Developer guide'],
    ] as const) {
      await page.setViewportSize({ width: 390, height });
      await page.goto(path);
      const menu = page.locator('.menu-phone');
      await expect(menu.locator(':scope > summary'), path).not.toHaveAttribute('aria-current');
      await menu.locator(':scope > summary').click();
      await expect(menu.locator('.menu-fold[open] > summary'), path).toHaveText([fold]);
      const link = menu.getByRole('link', { name: entry, exact: true });
      await expect(link, path).toHaveAttribute('aria-current', /./);
      await expect(link, path).toBeInViewport({ ratio: 1 });
      await link.click({ trial: true });
    }
  });

  test('its last entry names the appearance it switches to, switches it and leaves the menu open', async ({ page }) => {
    await page.emulateMedia({ colorScheme: 'dark' });
    await page.goto('/');
    await expect(page.locator('[data-appearance-toggle]')).toBeHidden();
    const menu = page.locator('.menu-phone');
    await menu.locator(':scope > summary').click();
    await menu.getByRole('button', { name: 'Switch to light mode', exact: true }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'balanced');
    await expect(menu).toHaveAttribute('open');
    await expect(menu.getByRole('button', { name: 'Switch to dark mode', exact: true })).toBeFocused();
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'balanced');
  });
});

for (const viewport of [{ width: 390, height: 844 }, { width: 360, height: 740 }, { width: 320, height: 640 }]) {
  test(`${viewport.width}px: the menu is one column of 44 px rows and, unfolded, says that it goes on until its end`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await page.goto('/');
    await expect(panel(page, 'Features')).toBeHidden();
    await expect(panel(page, 'Get started')).toBeHidden();
    await expect(navigation(page).locator('.menu-source')).toBeHidden();
    await openMenuPanel(page, 'Features');
    const menu = await openMenuPanel(page, 'Get started');
    await expect(menu.locator(':scope > summary')).toHaveText('Menu');
    const body = menu.locator('.menu-panel-body');

    const rows = await menu.locator('.menu-entry, .menu-fold > summary, .menu-phone-end button').evaluateAll((elements) => elements.map((element) => {
      const box = element.getBoundingClientRect();
      const inset = parseFloat(getComputedStyle(element).paddingLeft);
      return { left: Math.round(box.left + inset), height: box.height, cut: element.scrollWidth > element.clientWidth };
    }));
    expect(new Set(rows.map((row) => row.left)).size, 'One column').toBe(1);
    for (const row of rows) expect(row).toMatchObject({ cut: false });
    expect(Math.min(...rows.map((row) => row.height))).toBeGreaterThanOrEqual(44);

    const more = body.locator('.menu-more');
    await expect(more).toBeVisible();
    await expect(more).toBeInViewport({ ratio: 1 });
    await body.evaluate((element) => element.scrollTo(0, element.scrollHeight));
    await expect(more).toBeHidden();
    const last = body.getByRole('button', { name: /^Switch to/ });
    await expect(last).toBeInViewport({ ratio: 1 });
    // A trial click runs every actionability check, including that nothing covers the entry.
    await last.click({ trial: true });
    await noHorizontalScroll(page);
  });
}

test('at 720x450, a zoomed desktop window, both panels say that they go on when they do', async ({ page }) => {
  await page.setViewportSize({ width: 720, height: 450 });
  await page.goto('/');
  for (const title of ['Features', 'Get started'] as const) {
    const body = (await openMenuPanel(page, title)).locator('.menu-panel-body');
    // What is cut is an entry, not only the panel's own margin below the last one.
    const cut = await body.evaluate((element) => [...element.querySelectorAll('.menu-entry')].some((entry) => entry.getBoundingClientRect().bottom > element.getBoundingClientRect().bottom));
    if (cut) await expect(body.locator('.menu-more'), title).toBeVisible();
    else await expect(body.locator('.menu-more'), title).toBeHidden();
    const last = body.getByRole('link').last();
    await last.focus();
    await expect(last).toBeInViewport({ ratio: 1 });
    await last.click({ trial: true });
  }
});

for (const viewport of [{ width: 390, height: 844 }, { width: 320, height: 568 }]) {
  test.describe(`${viewport.width}px, by touch`, () => {
    test.use({ viewport, hasTouch: true, isMobile: true });

    test('"More below" shows the next entries and opens none', async ({ page }) => {
      await page.goto('/');
      await page.locator('.menu-phone > summary').tap();
      const body = page.locator('.menu-phone .menu-panel-body');
      for (const fold of await body.locator('.menu-fold > summary').all()) await fold.tap();
      await body.evaluate((element) => element.scrollTo(0, 0));
      const more = body.locator('.menu-more');
      await more.tap();
      await expect.poll(() => body.evaluate((element) => element.scrollTop)).toBeGreaterThan(200);
      await expect(page.locator('.menu-phone')).toHaveAttribute('open');
      expect(new URL(page.url()).pathname).toBe('/');
    });

    test('an entry that leads to a place on the page closes the menu over it', async ({ page }) => {
      await page.goto('/');
      await page.locator('.menu-phone > summary').tap();
      await page.locator('.menu-phone').getByRole('link', { name: 'Invited to a server' }).tap();
      await expect(page.locator('.menu-phone')).not.toHaveAttribute('open');
      await expect(page.locator('#invited-title')).toBeInViewport({ ratio: 1 });
    });
  });
}

test.describe('by touch on a tablet and a phone held sideways', () => {
  test.use({ hasTouch: true, isMobile: true });

  test('every target of the header, its panels and the footer is at least 44 px high', async ({ page }) => {
    for (const viewport of [{ width: 1024, height: 768 }, { width: 820, height: 1180 }, { width: 844, height: 390 }]) {
      await page.setViewportSize(viewport);
      await page.goto('/');
      for (const title of ['Features', 'Get started'] as const) {
        await openMenuPanel(page, title);
        const small = await page.locator('.site-header :is(summary, button, .brand, .menu-source, .header-install, .menu-group-title a, .menu-entry), .site-footer a')
          .filter({ visible: true }).evaluateAll((targets) => targets.filter((target) => target.getBoundingClientRect().height < 44)
            .map((target) => `${target.textContent!.trim()} ${target.getBoundingClientRect().height}`));
        expect(small, `${title} at ${viewport.width}px`).toEqual([]);
        await noHorizontalScroll(page);
      }
    }
  });
});

for (const press of ['click', 'Enter'] as const) {
  test(`an entry for a place on the same page closes its panel by ${press} and leaves the heading below the header`, async ({ page }) => {
    await page.goto(INSTALLATION.split('#')[0]);
    const started = await openMenuPanel(page, 'Get started');
    const entry = started.getByRole('link', { name: 'Install', exact: true });
    if (press === 'click') await entry.click();
    else {
      await entry.focus();
      await page.keyboard.press('Enter');
    }
    await expect(started).not.toHaveAttribute('open');
    const heading = page.locator('#one-command-install');
    await expect(heading).toBeInViewport({ ratio: 1 });
    const bottom = await page.locator('.site-header').evaluate((element) => element.getBoundingClientRect().bottom);
    expect((await heading.boundingBox())!.y).toBeGreaterThanOrEqual(bottom + 8);
  });
}

for (const viewport of [{ width: 1440, height: 900 }, { width: 844, height: 390 }]) {
  test(`${viewport.width}px: the keyboard in the header keeps the reader's place on the page`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await page.goto('/features/movies/');
    const place = () => page.evaluate(() => scrollY);
    await page.evaluate(() => {
      scrollTo(0, 3000);
      document.querySelector<HTMLElement>('main a[href]')!.focus({ preventScroll: true });
    });
    const start = await place();
    // From the page's first link the keyboard enters the header at its end.
    for (let step = 0; step < 4; step++) await page.keyboard.press('Shift+Tab');
    await expect(page.locator('.site-header :focus')).toHaveCount(1);
    expect(await place(), 'Tab').toBe(start);

    // A click by the test itself may scroll the page first, so the place is taken once the panel is open.
    await openMenuPanel(page, 'Get started');
    const opened = await place();
    await page.keyboard.press('Escape');
    expect(await place(), 'Escape').toBe(opened);
  });
}

for (const viewport of [{ width: 844, height: 340 }, { width: 740, height: 360 }, { width: 320, height: 256 }]) {
  test(`${viewport.width}x${viewport.height}, a low window: the header is there and its menu opens inside the window`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await page.goto('/');
    await expect(page.locator('.site-header')).toBeInViewport({ ratio: 1 });
    await expect(install(page)).toBeInViewport({ ratio: 1 });
    const body = (await openMenuPanel(page, 'Get started')).locator('.menu-panel-body');
    const box = (await body.boundingBox())!;
    expect(box.y).toBeGreaterThan(0);
    expect(box.y + box.height).toBeLessThanOrEqual(viewport.height);
  });
}

test('with text at twice its size the header changes to the phone menu at larger widths and keeps its controls apart, whole and inside the window', async ({ page }) => {
  for (const width of [320, 360, 390, 500, 641, 660, 700, 760, 820, 860, 900, 960, 1024, 1440]) {
    await page.setViewportSize({ width, height: 800 });
    await page.goto('/');
    const { room, row, name, phone, panels } = await page.evaluate(() => {
      // A browser that enlarges text alone enlarges the em of the header's own queries with it.
      const elements = [document.querySelector<HTMLElement>('.site-header')!, ...document.querySelectorAll<HTMLElement>('.site-header *')];
      const sizes = elements.map((element) => parseFloat(getComputedStyle(element).fontSize) * 2);
      elements.forEach((element, index) => { element.style.fontSize = `${sizes[index]}px`; });
      const box = (selector: string) => document.querySelector(selector)!.getBoundingClientRect();
      const [brand, word] = [box('.brand'), box('.brand span')];
      const shown = (selector: string) => document.querySelector(selector)!.getClientRects().length > 0;
      return {
        room: document.documentElement.clientWidth,
        row: [...document.querySelectorAll('.header-inner > .brand, .header-inner nav > *, .header-actions > *')]
          .filter((element) => element.getClientRects().length > 0)
          .map((element) => ({ left: element.getBoundingClientRect().left, right: element.getBoundingClientRect().right })),
        name: word.width === 0 || word.top >= brand.bottom ? 'away' : word.top >= brand.top && word.bottom <= brand.bottom && word.right <= brand.right ? 'whole' : 'cut',
        phone: shown('.menu-phone'),
        panels: shown('.menu-panel'),
      };
    });
    expect(row.at(-1)!.right, `${width}px`).toBeLessThanOrEqual(room);
    row.slice(1).forEach((box, index) => expect(box.left, `${width}px, control ${index + 1}`).toBeGreaterThanOrEqual(row[index].right - 0.5));
    expect(name, `${width}px, the name beside the mark`).toMatch(/^(whole|away)$/);
    expect([phone, panels], `${width}px`).toEqual(width < 736 ? [true, false] : [false, true]);
    // The menu of this size opens inside the window like the others.
    await page.locator('.site-header summary').filter({ visible: true }).first().click();
    const body = (await page.locator('.site-header [data-site-menu][open] .menu-panel-body').boundingBox())!;
    expect(body.x, `${width}px`).toBeGreaterThanOrEqual(0);
    expect(body.x + body.width, `${width}px`).toBeLessThanOrEqual(room);
  }
});

test('the name stands beside the mark from 390 px on, also where the panels take the place of the phone menu', async ({ page }) => {
  await page.goto('/');
  for (const width of [390, 640, 641, 700, 860, 1024]) {
    await page.setViewportSize({ width, height: 800 });
    const [brand, name] = [(await page.locator('.brand').boundingBox())!, (await page.locator('.brand span').boundingBox())!];
    expect(name.y + name.height, `${width}px`).toBeLessThanOrEqual(brand.y + brand.height);
  }
});

test('the way back past the logo reaches the skip link without moving the page', async ({ page }) => {
  await page.goto('/features/movies/');
  await page.evaluate(() => {
    scrollTo(0, 3000);
    document.querySelector<HTMLElement>('.brand')!.focus({ preventScroll: true });
  });
  await page.keyboard.press('Shift+Tab');
  const skip = page.getByRole('link', { name: 'Skip to content' });
  await expect(skip).toBeFocused();
  await expect(skip).toBeInViewport({ ratio: 1 });
  expect(await page.evaluate(() => scrollY)).toBe(3000);
  await page.keyboard.press('Enter');
  await expect(page.locator('main')).toBeInViewport();
});

for (const width of [1440, 1024, 700, 641, 390, 360, 320]) {
  test(`${width}px: Install stands in the header of every page and leads to the installation, and nothing in the row overlaps`, async ({ page }) => {
    await page.setViewportSize({ width, height: 800 });
    for (const path of pageKinds) {
      await page.goto(path);
      await expect(install(page), path).toBeInViewport({ ratio: 1 });
      await expect(install(page), path).toHaveAttribute('href', INSTALLATION);
      const row = await page.locator('.brand, .site-header nav, .header-actions').evaluateAll((elements) => elements.map((element) => {
        const box = element.getBoundingClientRect();
        return [box.left, box.right];
      }));
      for (let index = 1; index < row.length; index++) expect(row[index][0], path).toBeGreaterThanOrEqual(row[index - 1][1]);
      expect(row.at(-1)![1], path).toBeLessThanOrEqual(width);
      await noHorizontalScroll(page);
    }
  });
}

for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
  test(`${viewport.width}px: the header stays in view, slimmer once the page scrolls, without moving the page, and covers no heading a link leads to`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await page.goto('/features/');
    const header = page.locator('.site-header');
    const bottom = () => header.evaluate((element) => element.getBoundingClientRect().bottom);
    const full = await bottom();
    const headingAt = () => page.locator('#watching-title').evaluate((element) => element.getBoundingClientRect().top + scrollY);
    const place = await headingAt();
    await page.evaluate(() => scrollTo(0, 600));
    const slim = await bottom();
    expect(slim).toBeLessThan(full);
    expect(slim).toBeLessThanOrEqual(60);
    expect(await headingAt(), 'The page keeps its place under the header').toBeCloseTo(place, 0);
    await expect(install(page)).toBeInViewport({ ratio: 1 });

    for (const [path, target] of [['/features/#running', '#running-title'], [INSTALLATION, '#one-command-install'], ['/bac/#quality', '#quality-title']] as const) {
      await page.goto(path);
      const heading = page.locator(target);
      await expect(heading).toBeInViewport();
      const gap = await heading.evaluate((element) => element.getBoundingClientRect().top - document.querySelector('.site-header')!.getBoundingClientRect().bottom);
      expect(gap, path).toBeGreaterThanOrEqual(8);
    }
  });
}

for (const width of [1440, 820, 390]) {
  test(`${width}px: the logo, the content and the footer of every kind of page start at one edge`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 });
    for (const path of pageKinds) {
      await page.goto(path);
      const edges = await page.evaluate(() => {
        const left = (selector: string) => {
          const element = [...document.querySelectorAll(selector)].find((candidate) => candidate.getBoundingClientRect().width > 0);
          return element === undefined ? null : Math.round(element.getBoundingClientRect().left);
        };
        return {
          logo: left('.brand'),
          footer: left('.footer-main'),
          // The first text that is not centred: a section's or the page's title, or the chapter list beside it.
          content: left('.sidebar-search') ?? left('.chapter-navigation > summary') ?? left('.home-section h2') ?? left('main h1'),
        };
      });
      expect(edges, path).toEqual({ logo: edges.logo, footer: edges.logo, content: edges.logo });
    }
  });
}

test('the homepage answers an invitation in a section of its own, as wide as the page, under the name the menu gives it', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/');
  await (await openMenuPanel(page, 'Get started')).getByRole('link', { name: 'Invited to a server', exact: true }).click();
  const section = page.getByRole('region', { name: 'Invited to a server', exact: true });
  await expect(section.getByRole('heading', { name: 'Invited to a server', exact: true })).toBeInViewport({ ratio: 1 });
  expect((await section.boundingBox())!.width).toBe((await page.locator('.footer-main').boundingBox())!.width);
});

test.describe('footer', () => {
  test('three named groups hold the ways a visitor needs, in the width of the page, and what leaves the site has the arrow', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/');
    const footer = page.getByRole('navigation', { name: 'Footer navigation' });
    await expect(footer.getByRole('heading')).toHaveText(['Set up', 'Features and manuals', 'Project']);
    const links = (group: string) => footer.getByRole('list', { name: group, exact: true }).getByRole('link')
      .evaluateAll((elements) => elements.map((element) => [element.textContent!.trim(), element.getAttribute('href')]));
    expect(await links('Set up')).toEqual([
      ['Install', INSTALLATION],
      ['What you need', '/docs/operator-guide/getting-started/system-requirements/'],
      ['Try it beside your server', '/docs/operator-guide/getting-started/migrating-to-baander/'],
      ['Connect a phone or TV', '/docs/operator-guide/getting-started/connecting-a-phone-or-tv/'],
      ['Invited to a server', '/#invited'],
    ]);
    expect(await links('Features and manuals')).toEqual([
      ['All features', '/features/'],
      ['Operator manual', '/docs/operator-guide/'],
      ['Developer guide', '/docs/developer-guide/'],
      ['Audio Core', '/bac/'],
      ['Design system', '/design-system/'],
    ]);
    expect(await links('Project')).toEqual([
      ['Contribute', '/docs/developer-guide/contributing/contributing/'],
      ['Source code', 'https://github.com/baander-app/baander'],
      ['Report a problem', 'https://github.com/baander-app/baander/issues'],
      ['Apache-2.0 license', 'https://github.com/baander-app/baander/blob/master/LICENSE.md'],
      ['Third-party licenses', '/licensing/'],
    ]);
    const arrows = await page.locator('.site-footer :is(li, .footer-maker) a').evaluateAll((elements) => elements.map((element) => [
      !element.getAttribute('href')!.startsWith('/'), element.querySelector('.arrow') !== null,
    ]));
    for (const [leaves, arrow] of arrows) expect(arrow).toBe(leaves);
    const widths = await page.evaluate(() => ['.footer-main', '.home-section'].map((selector) => document.querySelector(selector)!.getBoundingClientRect().width));
    expect(widths[0]).toBe(widths[1]);
  });

  test('its links are 44 px high on a phone and nothing overflows', async ({ page }) => {
    await page.goto('/');
    for (const width of [390, 320]) {
      await page.setViewportSize({ width, height: 844 });
      const heights = await page.locator('.site-footer li a, .footer-maker a').evaluateAll((elements) => elements.map((element) => element.getBoundingClientRect().height));
      expect(Math.min(...heights)).toBeGreaterThanOrEqual(44);
      await noHorizontalScroll(page);
    }
  });
});

for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
  test(`${viewport.width}px: text is at least 12 px and every target outside a sentence at least 24 px high`, async ({ page }) => {
    await page.setViewportSize(viewport);
    for (const path of pageKinds) {
      await page.goto(path);
      const small = await page.evaluate(() => {
        const visible = (element: Element) => element.checkVisibility({ visibilityProperty: true }) && element.closest('.visually-hidden, svg, .skip-link') === null;
        const texts = [...document.querySelectorAll('body *')].filter((element) => visible(element)
          && [...element.childNodes].some((node) => node.nodeType === Node.TEXT_NODE && node.textContent!.trim() !== '')
          && parseFloat(getComputedStyle(element).fontSize) < 12);
        // A link inside a sentence is exempt; its line gives the finger room.
        const inSentence = (link: Element) => {
          const parent = link.parentElement!;
          return getComputedStyle(link).display === 'inline' && parent.textContent!.trim().length > link.textContent!.trim().length;
        };
        const targets = [...document.querySelectorAll('a[href], button, summary')].filter((element) => visible(element)
          && !inSentence(element) && element.getBoundingClientRect().height < 24);
        const name = (element: Element) => `${element.localName}.${element.className} "${element.textContent!.trim().slice(0, 40)}"`;
        return { texts: texts.map(name), targets: targets.map((element) => `${name(element)} ${element.getBoundingClientRect().height}`) };
      });
      expect(small, path).toEqual({ texts: [], targets: [] });
    }
  });
}
