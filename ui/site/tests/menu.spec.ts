import { test as base, expect, type Page } from '@playwright/test';
import { openMenuPanel } from './site-menu';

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

  test('a keyboard user opens Resources onto its first entry, and Escape closes it back onto Resources', async ({ page }) => {
    await page.goto('/');
    const resources = panel(page, 'Resources');
    await page.getByRole('link', { name: 'Bånder home' }).focus();
    await page.keyboard.press('Tab');
    await expect(panel(page, 'Product').locator(':scope > summary')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(resources.locator(':scope > summary')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(resources).toHaveAttribute('open', '');
    await expect(resources.getByRole('link', { name: 'Install', exact: true })).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(resources).not.toHaveAttribute('open');
    await expect(resources.locator(':scope > summary')).toBeFocused();
  });

  test('focus leaving a panel, an outside click and the other panel each close it', async ({ page }) => {
    await page.goto('/');
    const product = panel(page, 'Product');
    const resources = panel(page, 'Resources');
    await product.locator(':scope > summary').click();
    await expect(product).toHaveAttribute('open', '');
    await page.getByRole('link', { name: 'Bånder home' }).focus();
    await expect(product).not.toHaveAttribute('open');

    await product.locator(':scope > summary').click();
    await page.mouse.click(40, 600);
    await expect(product).not.toHaveAttribute('open');

    await resources.locator(':scope > summary').click();
    await expect(resources).toHaveAttribute('open', '');
    await product.locator(':scope > summary').click();
    await expect(product).toHaveAttribute('open', '');
    await expect(resources).not.toHaveAttribute('open');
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
    await expect(panel(page, 'Product').getByRole('link', { name: 'All features', exact: true })).toBeVisible();
    expect(shifts).toEqual([]);
    expect(await layout()).toEqual(before);
  });

  test('the menu marks the current page, its section and the panel that holds it', async ({ page }) => {
    await page.goto('/docs/developer-guide/testing/');
    await expect(panel(page, 'Resources').locator(':scope > summary')).toHaveAttribute('aria-current', 'true');
    await expect(panel(page, 'Product').locator(':scope > summary')).not.toHaveAttribute('aria-current');
    const resources = await openMenuPanel(page, 'Resources');
    await expect(resources.getByRole('link', { name: 'Developer guide', exact: true })).toHaveAttribute('aria-current', 'true');
    await expect(resources.getByRole('link', { name: 'Operator manual', exact: true })).not.toHaveAttribute('aria-current');

    await page.goto('/features/player/');
    await expect(panel(page, 'Product').locator(':scope > summary')).toHaveAttribute('aria-current', 'true');
    await expect(panel(page, 'Resources').locator(':scope > summary')).not.toHaveAttribute('aria-current');
    const product = await openMenuPanel(page, 'Product');
    await expect(product.getByRole('link', { name: 'Player', exact: true })).toHaveAttribute('aria-current', 'page');
    await expect(product.getByRole('link', { name: 'All features', exact: true })).toHaveAttribute('aria-current', 'true');
    await expect(product.getByRole('link', { name: 'Equalizer', exact: true })).not.toHaveAttribute('aria-current');

    await page.goto('/bac/');
    await expect((await openMenuPanel(page, 'Resources')).getByRole('link', { name: 'Audio Core', exact: true }))
      .toHaveAttribute('aria-current', 'page');
  });

  test('Product lists the feature pages by name under their groups, and Resources opens with the installation and describes every entry', async ({ page }) => {
    await page.goto('/features/');
    const groups = await page.locator('.feature-group').evaluateAll((sections) => sections.map((section) => ({
      title: section.querySelector('h2')!.textContent!,
      pages: [...section.querySelectorAll('.rows a')].map((link) => link.getAttribute('href')),
    })));
    const product = await openMenuPanel(page, 'Product');
    await expect(product.locator('.menu-entry-description')).toHaveCount(0);
    const listed = await product.locator('.menu-group').evaluateAll((elements) => elements.map((element) => ({
      title: element.querySelector('.menu-group-title')?.textContent ?? null,
      pages: [...element.querySelectorAll('a')].map((link) => link.getAttribute('href')),
    })));
    expect(listed).toEqual([{ title: null, pages: ['/features/'] }, ...groups]);

    const resources = await openMenuPanel(page, 'Resources');
    await expect(resources.getByRole('link')).toHaveText(['Install', 'What you need', 'Move from another server', 'Invited to a server', 'Operator manual', 'Developer guide', 'Audio Core']);
    for (const entry of await resources.locator('.menu-entry').all()) await expect(entry.locator('.menu-entry-description')).toHaveText(/\S/);
  });

  test('every link fits without scrolling at desktop sizes, and no panel says that it goes on', async ({ page }) => {
    await page.goto('/');
    for (const viewport of [{ width: 1440, height: 900 }, { width: 1024, height: 768 }]) {
      await page.setViewportSize(viewport);
      for (const title of ['Product', 'Resources'] as const) {
        const body = (await openMenuPanel(page, title)).locator('.menu-panel-body');
        const size = await body.evaluate((element) => ({ client: element.clientHeight, scroll: element.scrollHeight }));
        expect(size.client, title).toBeLessThanOrEqual(400);
        expect(size.scroll, title).toBe(size.client);
        for (const link of await body.getByRole('link').all()) await expect(link).toBeInViewport({ ratio: 1 });
        await expect(body.locator('.menu-more')).toBeHidden();
        await noHorizontalScroll(page);
      }
    }
  });

  test('an open panel has a boundary that stands out from the page in both themes', async ({ page }) => {
    for (const colorScheme of ['dark', 'light'] as const) {
      await page.emulateMedia({ colorScheme });
      await page.goto('/features/');
      const body = (await openMenuPanel(page, 'Product')).locator('.menu-panel-body');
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

  test('the keyboard focus surrounds the whole entry, description included', async ({ page }) => {
    await page.goto('/');
    const resources = await openMenuPanel(page, 'Resources');
    await expect(resources.getByRole('link').first()).toBeFocused();
    await page.keyboard.press('Tab');
    const entry = resources.locator('.menu-entry').nth(1);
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
  });

  test('at 760px the Resources panel opens inside the viewport', async ({ page }) => {
    await page.setViewportSize({ width: 760, height: 900 });
    await page.goto('/');
    const resources = await openMenuPanel(page, 'Resources');
    const width = await page.evaluate(() => document.documentElement.clientWidth);
    const box = (await resources.locator('.menu-panel-body').boundingBox())!;
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(width);
    await expect(resources.getByRole('link', { name: 'Audio Core', exact: true })).toBeVisible();
    await noHorizontalScroll(page);
  });
});

test.describe('without JavaScript', () => {
  test.use({ javaScriptEnabled: false, viewport: { width: 1440, height: 900 } });

  test('both panels open and close by click and every entry link is reachable', async ({ page }) => {
    await page.goto('/');
    const product = panel(page, 'Product');
    const resources = panel(page, 'Resources');
    for (const disclosure of [product, resources]) {
      await disclosure.locator(':scope > summary').click();
      await expect(disclosure).toHaveAttribute('open', '');
      const links = disclosure.locator('.menu-panel-body a');
      expect(await links.count()).toBeGreaterThan(0);
      for (const link of await links.all()) {
        await expect(link).toBeVisible();
        await expect(link).toHaveAttribute('href', /^\//);
      }
    }
    await expect(product).not.toHaveAttribute('open');
    await resources.locator(':scope > summary').click();
    await expect(resources).not.toHaveAttribute('open');
    await expect(page.getByRole('button', { name: 'Search' })).toHaveCount(0);
    await expect(install(page)).toBeVisible();
  });
});

for (const viewport of [{ width: 390, height: 844 }, { width: 360, height: 740 }, { width: 320, height: 640 }]) {
  test(`${viewport.width}px: the menu is one column of 44 px targets that opens with Install and says that it goes on until its end`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await page.goto('/');
    await expect(panel(page, 'Product')).toBeHidden();
    await expect(panel(page, 'Resources')).toBeHidden();
    await expect(navigation(page).locator('.menu-source')).toBeHidden();
    const menu = await openMenuPanel(page, 'Resources');
    await expect(menu.locator(':scope > summary')).toHaveText('Menu');
    const body = menu.locator('.menu-panel-body');
    await expect(menu.locator('.menu-section-title')).toHaveText(['Resources', 'Product']);
    const first = menu.locator('.menu-entry').first().getByRole('link');
    await expect(first).toHaveText('Install');
    await expect(first).toHaveAttribute('href', INSTALLATION);
    await expect(first).toBeInViewport({ ratio: 1 });

    const entries = await menu.locator('.menu-entry').evaluateAll((elements) => elements.map((element) => {
      const box = element.getBoundingClientRect();
      return { left: box.left, height: box.height, cut: element.querySelector('a')!.scrollWidth > element.querySelector('a')!.clientWidth };
    }));
    expect(new Set(entries.map((entry) => entry.left)).size, 'One column').toBe(1);
    for (const entry of entries) expect(entry).toMatchObject({ cut: false });
    expect(Math.min(...entries.map((entry) => entry.height))).toBeGreaterThanOrEqual(44);
    const sizes = await menu.evaluate((element) => ['.menu-section-title', '.menu-group-title'].map((selector) => parseFloat(getComputedStyle(element.querySelector(selector)!).fontSize)));
    expect(sizes[0], 'A panel title is larger than a group title').toBeGreaterThan(sizes[1] + 4);

    const more = body.locator('.menu-more');
    await expect(more).toBeVisible();
    await expect(more).toBeInViewport({ ratio: 1 });
    const last = body.locator('a').last();
    await expect(last).toHaveAccessibleName(/^Source/);
    await expect(last).toHaveAttribute('href', 'https://github.com/baander-app/baander');
    await body.evaluate((element) => element.scrollTo(0, element.scrollHeight));
    await expect(more).toBeHidden();
    await expect(last).toBeInViewport({ ratio: 1 });
    // A trial click runs every actionability check, including that nothing covers the link, without
    // following it to the source repository.
    await last.click({ trial: true });
    await noHorizontalScroll(page);
  });
}

test('at 720x450, a zoomed desktop window, both panels say that they go on when they do', async ({ page }) => {
  await page.setViewportSize({ width: 720, height: 450 });
  await page.goto('/');
  for (const title of ['Product', 'Resources'] as const) {
    const body = (await openMenuPanel(page, title)).locator('.menu-panel-body');
    // What is cut is an entry, not only the panel's own margin below the last one.
    const cut = await body.evaluate((element) => [...element.querySelectorAll('a')].at(-1)!.getBoundingClientRect().bottom > element.getBoundingClientRect().bottom);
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

for (const press of ['click', 'Enter'] as const) {
  test(`an entry for a place on the same page closes its panel by ${press} and leaves the heading below the header`, async ({ page }) => {
    await page.goto(INSTALLATION.split('#')[0]);
    const resources = await openMenuPanel(page, 'Resources');
    const entry = resources.getByRole('link', { name: 'Install', exact: true });
    await expect(entry).toBeFocused();
    if (press === 'click') await entry.click();
    else await page.keyboard.press('Enter');
    await expect(resources).not.toHaveAttribute('open');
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
    await openMenuPanel(page, 'Resources');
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
    const body = (await openMenuPanel(page, 'Resources')).locator('.menu-panel-body');
    const box = (await body.boundingBox())!;
    expect(box.y).toBeGreaterThan(0);
    expect(box.y + box.height).toBeLessThanOrEqual(viewport.height);
  });
}

test('with text at twice its size the header keeps its controls apart and inside the window', async ({ page }) => {
  for (const width of [360, 390, 500, 660, 760, 820, 960, 1024, 1440]) {
    await page.setViewportSize({ width, height: 800 });
    await page.goto('/');
    const row = await page.evaluate(() => {
      const elements = [...document.querySelectorAll<HTMLElement>('.site-header *')];
      const sizes = elements.map((element) => parseFloat(getComputedStyle(element).fontSize) * 2);
      elements.forEach((element, index) => { element.style.fontSize = `${sizes[index]}px`; });
      return [...document.querySelectorAll('.header-inner > .brand, .header-inner nav > *, .header-actions > *')]
        .filter((element) => element.getClientRects().length > 0)
        .map((element) => ({ left: element.getBoundingClientRect().left, right: element.getBoundingClientRect().right }));
    });
    expect(row.at(-1)!.right, `${width}px`).toBeLessThanOrEqual(width);
    row.slice(1).forEach((box, index) => expect(box.left, `${width}px, control ${index + 1}`).toBeGreaterThanOrEqual(row[index].right - 0.5));
  }
});

test('on a phone the menu switches between light and dark and stays open', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.emulateMedia({ colorScheme: 'dark' });
  await page.goto('/');
  await expect(page.locator('[data-appearance-toggle]')).toBeHidden();
  const menu = await openMenuPanel(page, 'Product');
  await menu.getByRole('button', { name: 'Switch between light and dark' }).click();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'balanced');
  await expect(menu).toHaveAttribute('open');
  await page.reload();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'balanced');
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

test.describe('footer', () => {
  test('it holds the ways a visitor needs, on one row width with the page', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/');
    const links = page.getByRole('navigation', { name: 'Footer navigation' }).getByRole('link');
    expect(await links.evaluateAll((elements) => elements.map((element) => [element.textContent!.trim(), element.getAttribute('href')]))).toEqual([
      ['Install', INSTALLATION],
      ['Requirements', '/docs/operator-guide/getting-started/system-requirements/'],
      ['Manual', '/docs/operator-guide/'],
      ['Features', '/features/'],
      ['Source', 'https://github.com/baander-app/baander'],
      ['Report a problem', 'https://github.com/baander-app/baander/issues'],
      ['Apache-2.0 license', 'https://github.com/baander-app/baander/blob/master/LICENSE.md'],
    ]);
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
