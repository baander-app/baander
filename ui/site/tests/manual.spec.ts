import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test as base, expect, type Page } from '@playwright/test';

// How a reader finds the way in the manual and in the pages beside it: the sidebar, the breadcrumb,
// the previous and the next page, and the list of a page's sections.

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
    expect(outbound, 'The manual must load without external services').toEqual([]);
  }, { auto: true }],
});

const site = fileURLToPath(new URL('../../../var/website', import.meta.url));
const published = [...readFileSync(`${site}/sitemap.xml`, 'utf8').matchAll(/<loc>https:\/\/baander\.app([^<]+)<\/loc>/g)].map((match) => match[1]);
const manual = published.filter((path) => path.startsWith('/docs/'));

const OPERATOR = '/docs/operator-guide/';
const DEVELOPER = '/docs/developer-guide/';
const SCAN = `${OPERATOR}commands/app-library-scan/`;
const INSTALL = `${OPERATOR}getting-started/installation/`;
/** A page with one second-level heading and seven of the third level below it. */
const SETTINGS = `${OPERATOR}configuration/server-settings/`;

const sidebar = (page: Page) => page.getByRole('navigation', { name: 'Manual chapters' });
const bar = (page: Page) => page.locator('[data-section-bar]');
const scrolled = (page: Page) => page.evaluate(() => Math.round(scrollY));

/** Presses the bar where it stands, as a visitor does; a locator's click would first scroll the page to it. */
async function pressBar(page: Page): Promise<void> {
  const box = (await bar(page).locator('summary').boundingBox())!;
  await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
}

interface Landmarks {
  current: string[];
  chapters: string[];
  other: string[];
  order: string[];
  crumbs: { name: string; href: string | null }[];
  previous: string | null;
  next: string | null;
}

/** What the built pages say about their place, read from the files as they are published. */
async function landmarks(page: Page, paths: string[]): Promise<Record<string, Landmarks>> {
  await page.goto('/404.html');
  return page.evaluate(async (paths) => Object.fromEntries(await Promise.all(paths.map(async (path) => {
    const html = await (await fetch(path)).text();
    const document = new DOMParser().parseFromString(html, 'text/html');
    const hrefs = (selector: string) => [...document.querySelectorAll(selector)].map((link) => link.getAttribute('href')!);
    return [path, {
      current: hrefs('.chapter-navigation a[aria-current="page"]'),
      chapters: [...document.querySelectorAll('.chapter-navigation details[open]')].map((details) => details.querySelector('summary')!.textContent!.trim()),
      other: hrefs('.chapter-navigation .chapter-others a'),
      order: hrefs('.chapter-navigation .chapter-list:not(.chapter-others) a'),
      crumbs: [...document.querySelectorAll('nav[aria-label="Breadcrumb"] :is(a, [aria-current])')].map((crumb) => ({ name: crumb.textContent!.trim(), href: crumb.getAttribute('href') })),
      previous: document.querySelector('.manual-pager [rel="prev"]')?.getAttribute('href') ?? null,
      next: document.querySelector('.manual-pager [rel="next"]')?.getAttribute('href') ?? null,
    }] as const;
  }))), paths);
}

test('the sidebar holds the manual the page is in, marks the page and leads to the other manual', async ({ page }) => {
  const pages = await landmarks(page, manual);
  for (const [path, { current, other }] of Object.entries(pages)) {
    expect(current, path).toEqual([path]);
    expect(other, path).toEqual(path.startsWith(OPERATOR) ? [DEVELOPER] : path.startsWith(DEVELOPER) ? [OPERATOR] : []);
  }
  for (const guide of [OPERATOR, DEVELOPER]) {
    const { order } = pages[guide];
    expect([...order].sort(), 'It lists every page of its manual once').toEqual(manual.filter((path) => path.startsWith(guide)).sort());
  }
  expect(pages['/docs/'].order).toEqual(['/docs/', OPERATOR, DEVELOPER]);
});

test('a page ends with the page before it and the page after it in the sidebar, within its manual', async ({ page }) => {
  const pages = await landmarks(page, manual);
  for (const guide of [OPERATOR, DEVELOPER]) {
    const { order } = pages[guide];
    for (const [position, path] of order.entries()) {
      expect([pages[path].previous, pages[path].next], path).toEqual([order[position - 1] ?? null, order[position + 1] ?? null]);
    }
  }
  expect([pages['/docs/'].previous, pages['/docs/'].next]).toEqual([null, null]);

  await page.goto(SCAN);
  const pager = page.getByRole('navigation', { name: 'Previous and next page' });
  await pager.getByRole('link', { name: 'Next: app:library:show' }).click();
  await expect(page.locator('main h1')).toContainText('app:library:show');
  await pager.getByRole('link', { name: 'Previous: app:library:scan' }).click();
  await expect(page).toHaveURL(new RegExp(`${SCAN}$`));
});

test('the pages about moving from one server follow the page they belong to', async ({ page }) => {
  const beside = `${OPERATOR}getting-started/migrating-to-baander/`;
  const audio = `${DEVELOPER}testing/web-audio-testing/`;
  const pages = await landmarks(page, [beside, audio]);
  const at = pages[beside].order.indexOf(beside);
  expect(pages[beside].order.slice(at + 1, at + 4)).toEqual(['plex', 'jellyfin', 'navidrome'].map((server) => `${OPERATOR}getting-started/migrating-from-${server}/`));
  expect(pages[audio].order[pages[audio].order.indexOf(audio) + 1]).toBe(`${DEVELOPER}testing/equalizer-qualification/`);
});

test('every page of the manual and beside it has a trail that starts at the homepage and ends on it', async ({ page }) => {
  const others = published.filter((path) => /^\/(?:bac|typography|concepts|deploy|strategy|licensing|design-system)\//.test(path));
  const pages = await landmarks(page, [...manual, ...others]);
  for (const [path, { crumbs }] of Object.entries(pages)) {
    expect(crumbs[0], path).toEqual({ name: 'Bånder', href: '/' });
    expect(crumbs.length, path).toBeGreaterThan(1);
    expect(crumbs.map(({ href }) => href === null), `${path}: only the last one is the page itself`).toEqual(crumbs.map((_, position) => position === crumbs.length - 1));
  }
  const trail = (path: string) => pages[path].crumbs.map(({ name }) => name).join(' / ');
  expect(trail(OPERATOR)).toBe('Bånder / Operator manual');
  expect(trail(SCAN)).toBe('Bånder / Operator manual / Commands / app:library:scan');
  expect(trail(`${OPERATOR}getting-started/migrating-from-plex/`)).toBe('Bånder / Operator manual / Getting Started / Try it beside your server / Migrating from Plex');
  expect(trail('/bac/')).toBe('Bånder / Audio Core');
  expect(trail('/design-system/')).toBe('Bånder / Developer guide / Design system');
  expect(trail('/design-system/color/')).toBe('Bånder / Developer guide / Design system / Color');
  expect(trail('/typography/')).toBe('Bånder / Developer guide / Design system / Typography');
  expect(trail('/concepts/')).toBe('Bånder / Developer guide / Concepts');
  expect(trail('/deploy/')).toBe('Bånder / Developer guide / Deployment preset');
  expect(trail('/strategy/')).toBe('Bånder / Developer guide / Strategy');
  expect(trail('/licensing/')).toBe('Bånder / Developer guide / Third-party licenses');
});

test('every page is at most two clicks away from the header and the footer', async ({ page }) => {
  await page.goto('/404.html');
  const reached = await page.evaluate(async () => {
    const links = async (path: string, selector: string) => {
      const document = new DOMParser().parseFromString(await (await fetch(path)).text(), 'text/html');
      return [...document.querySelectorAll(selector)].map((link) => link.getAttribute('href')!.split('#')[0]).filter((href) => href.startsWith('/'));
    };
    const first = [...new Set(await links('/', '.site-header a[href], .site-footer a[href]'))];
    const second = await Promise.all(first.map((path) => links(path, 'a[href]')));
    return [...new Set([...first, ...second.flat()])];
  });
  expect(published.filter((path) => !reached.includes(path) && !path.startsWith(`${OPERATOR}commands/app-`))).toEqual([]);
});

for (const [path, chapter] of [
  [SCAN, 'Commands'],
  [`${OPERATOR}commands/app-user-enable/`, 'Commands'],
  [`${OPERATOR}getting-started/migrating-from-navidrome/`, 'Getting Started'],
  [`${OPERATOR}configuration/server-settings/`, 'Configuration'],
  [`${OPERATOR}workers/worker-supervisor/`, 'Workers and Background Work'],
  [`${OPERATOR}media/subsonic-api/`, 'Media and Playback'],
  [`${OPERATOR}administration/registry/`, 'Administration'],
  [`${OPERATOR}operations/troubleshooting/`, 'Monitoring and Troubleshooting'],
  [`${OPERATOR}maintenance/outbound-provider-security/`, 'Maintenance and Security'],
  [`${DEVELOPER}getting-started/workflow-tooling/`, 'Developer Setup'],
  [`${DEVELOPER}contexts/user-preference/`, 'Bounded Contexts'],
  [`${DEVELOPER}testing/equalizer-qualification/`, 'Testing'],
  [`${DEVELOPER}contributing/packaged-inventory/`, 'Contributing and CI'],
  [`${DEVELOPER}architecture/cryptographic-inventory/`, 'System Architecture'],
  [`${DEVELOPER}development/video-playback-controls/`, 'Application Development'],
] as const) {
  test(`${path}: the sidebar shows the search, the chapter's name and the page, and leaves the page at its top`, async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 640 });
    await page.goto(path);
    await expect(page.getByRole('complementary').getByRole('button', { name: /Search/ })).toBeInViewport({ ratio: 1 });
    await expect(sidebar(page).locator('.chapter-fold > details[open]')).toHaveCount(1);
    await expect(sidebar(page).locator('.chapter-fold > details[open] > summary')).toHaveText(chapter);
    const current = sidebar(page).locator('a[aria-current="page"]');
    for (const shown of [sidebar(page).locator('.chapter-fold > details[open] > summary'), current]) {
      await expect(shown).toBeInViewport({ ratio: 1 });
      const covered = await shown.evaluate((element) => {
        const box = element.getBoundingClientRect();
        return !element.contains(document.elementFromPoint(box.left + 20, box.top + box.height / 2));
      });
      expect(covered, 'Nothing lies over it').toBe(false);
    }
    expect(await scrolled(page)).toBe(0);
  });
}

test('the commands stand folded in their groups, and only the group of the page is open', async ({ page }) => {
  await page.goto(`${OPERATOR}commands/`);
  const groups = sidebar(page).locator('.chapter-fold-group > details');
  expect(await groups.count()).toBeGreaterThan(10);
  await expect(sidebar(page).locator('.chapter-fold-group > details[open]')).toHaveCount(0);

  await page.goto(SCAN);
  const open = sidebar(page).locator('.chapter-fold-group > details[open]');
  await expect(open).toHaveCount(1);
  await expect(open.locator('summary')).toHaveText('Libraries & Catalog');
  await expect(open.locator('summary')).toBeInViewport({ ratio: 1 });
  for (const neighbor of ['app:library:member:revoke', 'app:library:show']) {
    await expect(sidebar(page).getByRole('link', { name: neighbor, exact: true })).toBeInViewport({ ratio: 1 });
  }
  const radio = groups.filter({ has: page.locator('summary', { hasText: 'Radio' }) });
  await radio.locator('summary').press('Enter');
  await expect(radio.getByRole('link', { name: 'app:radio:sync', exact: true })).toBeVisible();
  expect(await scrolled(page)).toBe(0);
});

for (const width of [860, 700, 390]) {
  test(`${width}px: the sidebar is folded above the text, which has the width of the page`, async ({ page }) => {
    await page.setViewportSize({ width, height: 844 });
    await page.goto(SCAN);
    const disclosure = page.locator('.chapter-navigation');
    await expect(disclosure).not.toHaveAttribute('open');
    await expect(disclosure.locator(':scope > summary')).toHaveText('Operator manualCommands');
    const [article, brand] = await Promise.all([page.locator('.manual-article').boundingBox(), page.locator('.brand').boundingBox()]);
    expect(article!.x).toBeCloseTo(brand!.x, 0);
    expect(article!.width).toBeGreaterThanOrEqual(width - 2 * brand!.x - 16);
    await expect(page.locator('main h1')).toBeInViewport({ ratio: 1 });

    await disclosure.locator(':scope > summary').click();
    await expect(sidebar(page).locator('a[aria-current="page"]')).toBeInViewport({ ratio: 1 });
    await expect(sidebar(page).locator('.chapter-fold > details[open] > summary')).toBeInViewport({ ratio: 1 });
    expect(await scrolled(page)).toBe(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
  });
}

test('the list of a page with few sections holds their subsections, and that of a page with many does not', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  const names = () => page.getByRole('navigation', { name: 'On this page' }).getByRole('link').allTextContents();
  const headings = (levels: string) => page.locator(`.manual-article :is(${levels})`).evaluateAll((elements) => elements.map((element) => element.textContent!.replace('¶', '').trim()));
  await page.goto(SETTINGS);
  expect(await page.locator('.manual-article h2').count()).toBeLessThan(4);
  expect((await names()).length).toBeGreaterThan(4);
  expect(await page.getByRole('navigation', { name: 'On this page' }).locator('ul ul a').count()).toBeGreaterThan(3);
  expect(await names()).toEqual(await headings('h2, h3'));
  await page.goto(INSTALL);
  expect(await names()).toEqual(await headings('h2'));
});

for (const [width, height] of [[1024, 900], [820, 1180], [390, 844]]) {
  test(`${width}px: the bar stays under the header, names the section in view and leads to another one`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await page.goto(SETTINGS);
    const title = bar(page).locator('summary');
    const list = bar(page).getByRole('navigation', { name: 'On this page' });
    await expect(title).toHaveText('On this page');

    await page.locator('#http-request-spans').evaluate((heading) => scrollBy(0, heading.getBoundingClientRect().top - 110));
    await expect(title).toHaveText('On this pageHTTP request spans');
    const edges = await page.evaluate(() => ({
      header: document.querySelector('.site-header')!.getBoundingClientRect().bottom,
      bar: document.querySelector('.section-bar')!.getBoundingClientRect(),
    }));
    expect(edges.bar.top).toBeCloseTo(edges.header - 1, 0);

    const place = await scrolled(page);
    await pressBar(page);
    await expect(list).toBeVisible();
    await expect(list.locator('a[aria-current="location"]')).toHaveText('HTTP request spans');
    const [listTop, barBottom] = await bar(page).evaluate((element) => [element.querySelector('nav')!.getBoundingClientRect().top, element.getBoundingClientRect().bottom]);
    expect(listTop, 'No line of the text shows between the bar and its list').toBeLessThanOrEqual(barBottom);
    expect(await list.evaluate((element) => element.getBoundingClientRect().bottom)).toBeLessThanOrEqual(height);
    expect(await scrolled(page), 'Opening the list leaves the page where it is').toBe(place);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);

    await list.getByRole('link', { name: 'Changing a setting' }).click();
    await expect(bar(page)).not.toHaveAttribute('open');
    await expect(title).toHaveText('On this pageChanging a setting');
    const gap = await page.locator('#changing-a-setting').evaluate((heading) => heading.getBoundingClientRect().top - document.querySelector('.section-bar')!.getBoundingClientRect().bottom);
    expect(gap, 'The heading stands clear of the bar').toBeGreaterThanOrEqual(8);
    expect(gap).toBeLessThanOrEqual(48);
  });

  test(`${width}px: what an address or the keyboard leads to stands below the bar`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    const clear = (selector: string) => page.locator(selector).first().evaluate((element) => element.getBoundingClientRect().top - document.querySelector('.section-bar')!.getBoundingClientRect().bottom);
    for (const [path, target] of [[SETTINGS, '#email-language'], ['/bac/', '#quality'], ['/typography/', '#script-rules'], ['/deploy/', '#example-presets']]) {
      await page.goto(path + target);
      await expect(page.locator(target)).toBeInViewport();
      expect(await clear(target), path).toBeGreaterThanOrEqual(0);
    }
    // Backwards through the links of a long text, each one comes into view from above.
    await page.goto(INSTALL);
    const links = page.locator('.manual-article p a:not(.heading-permalink)');
    await links.last().focus();
    for (let step = 0; step < 12; step++) {
      await page.keyboard.press('Shift+Tab');
      expect(await page.evaluate(() => document.activeElement!.getBoundingClientRect().top - document.querySelector('.section-bar')!.getBoundingClientRect().bottom)).toBeGreaterThanOrEqual(0);
    }
  });

  test(`${width}px: neither Tab nor Escape in the bar moves the page, and leaving it closes the list`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await page.goto(INSTALL);
    await page.evaluate(() => scrollTo(0, 3000));
    const place = await scrolled(page);
    const title = bar(page).locator('summary');
    await title.focus();
    expect(await scrolled(page)).toBe(place);
    await page.keyboard.press('Enter');
    await expect(bar(page)).toHaveAttribute('open', '');
    const links = bar(page).getByRole('link');
    for (let step = 0; step < await links.count(); step++) {
      await page.keyboard.press('Tab');
      await expect(links.nth(step)).toBeFocused();
      expect(await scrolled(page), `Tab ${step + 1}`).toBe(place);
    }
    await page.keyboard.press('Escape');
    await expect(bar(page)).not.toHaveAttribute('open');
    await expect(title).toBeFocused();
    expect(await scrolled(page)).toBe(place);

    // The focus stands in the header and in the bar without the page or the section's name moving either.
    const name = await title.textContent();
    await page.getByRole('banner').getByRole('link', { name: 'Install', exact: true }).focus();
    await title.focus();
    expect([await scrolled(page), await title.textContent()]).toEqual([place, name]);

    await page.keyboard.press('Enter');
    await page.mouse.click(width / 2, height - 20);
    await expect(bar(page)).not.toHaveAttribute('open');
    await title.press('Enter');
    await links.last().focus();
    await page.keyboard.press('Tab');
    await expect(bar(page)).not.toHaveAttribute('open');
  });
}

test('the button in the header leads to the section that the bar and the list then name', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/bac/');
  await page.getByRole('banner').getByRole('link', { name: 'Install', exact: true }).click();
  await expect(page).toHaveURL(/#one-command-install$/);
  await expect(bar(page).locator('summary')).toHaveText('On this pageOne-command install');
  await expect(page.locator('main h1')).toHaveText(/^Install\b/);
});

test('a section that was renamed keeps the address it had', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`${INSTALL}#installation-1`);
  const heading = page.getByRole('heading', { level: 2, name: /^Install from source/ });
  await expect(heading).toBeInViewport({ ratio: 1 });
  expect(await heading.evaluate((element) => element.getBoundingClientRect().top)).toBeLessThan(160);
});

test('a link in the bar that is pressed with the keyboard leads to its section, below the bar', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(INSTALL);
  await page.evaluate(() => scrollTo(0, 9000));
  await bar(page).locator('summary').press('Enter');
  await bar(page).getByRole('link', { name: 'Prerequisites' }).press('Enter');
  await expect(page).toHaveURL(/#prerequisites$/);
  await expect(bar(page)).not.toHaveAttribute('open');
  const gap = await page.locator('#prerequisites').evaluate((heading) => heading.getBoundingClientRect().top - document.querySelector('.section-bar')!.getBoundingClientRect().bottom);
  expect(gap).toBeGreaterThanOrEqual(8);
  expect(gap).toBeLessThanOrEqual(48);
});

test('a control in the sidebar takes the focus without moving the page', async ({ page }) => {
  await page.setViewportSize({ width: 1024, height: 700 });
  await page.goto(SCAN);
  await page.evaluate(() => scrollTo(0, 900));
  const place = await scrolled(page);
  await page.getByRole('complementary').getByRole('button', { name: /Search/ }).focus();
  for (let step = 0; step < 20; step++) {
    expect(await scrolled(page), `Tab ${step}`).toBe(place);
    await page.keyboard.press('Tab');
    const hidden = await page.evaluate(() => {
      const box = document.activeElement!.getBoundingClientRect();
      return !document.activeElement!.contains(document.elementFromPoint(box.left + 20, box.top + box.height / 2));
    });
    expect(hidden, `The control Tab ${step + 1} leads to is in view`).toBe(false);
  }
});

test('the wheel over a list that scrolls never moves the page, and over one that fits it does', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  for (const [path, moves] of [[SCAN, false], [OPERATOR, true], ['/design-system/color/', true]] as const) {
    await page.goto(path);
    const list = page.locator('.chapter-navigation');
    const box = (await list.boundingBox())!;
    await page.mouse.move(box.x + 100, box.y + 100);
    for (let turn = 0; turn < 12; turn++) {
      await page.mouse.wheel(0, 400);
      await page.waitForTimeout(20);
    }
    if (moves) await expect.poll(() => scrolled(page), path).toBeGreaterThan(400);
    else {
      await expect.poll(() => list.evaluate((element) => element.scrollHeight - element.clientHeight - element.scrollTop)).toBeLessThan(2);
      expect(await scrolled(page), path).toBe(0);
    }
  }
});

for (const width of [1440, 1024]) {
  test(`${width}px: with text twice as large the sidebar keeps its words inside it and apart`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 });
    await page.goto(SCAN);
    const faults = await page.evaluate(() => {
      const elements = [...document.querySelectorAll<HTMLElement>('.chapter-sidebar, .chapter-sidebar *')];
      const sizes = elements.map((element) => parseFloat(getComputedStyle(element).fontSize) * 2);
      elements.forEach((element, position) => { element.style.fontSize = `${sizes[position]}px`; });
      const sidebar = document.querySelector('.chapter-sidebar')!.getBoundingClientRect();
      const wide = elements.filter((element) => element.checkVisibility() && element.closest('svg') === null && element.getBoundingClientRect().width > 0
        && (element.getBoundingClientRect().right > sidebar.right + 1 || (element.scrollWidth > element.clientWidth + 2 && getComputedStyle(element).display !== 'inline')));
      const rows = [...document.querySelectorAll('.chapter-fold-group > details[open] li > a')].map((link) => link.getBoundingClientRect());
      const [chapter, group] = ['.chapter-fold > details[open] > summary', '.chapter-fold-group > details[open] > summary'].map((selector) => document.querySelector(selector)!.getBoundingClientRect());
      return {
        wide: wide.map((element) => `${element.localName}.${element.className} ${element.textContent!.trim().slice(0, 30)}`),
        overlapping: rows.filter((row, position) => position > 0 && row.top < rows[position - 1].bottom - 1).length,
        coveredGroup: Math.max(0, Math.round(chapter.bottom - group.top)),
      };
    });
    expect(faults).toEqual({ wide: [], overlapping: 0, coveredGroup: 0 });
    await expect(page.locator('.sidebar-search .search-key'), 'The key gives way to the label').toBeHidden();
  });
}

test('with text twice as large the trail wraps and stays inside a phone\'s window', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  for (const path of ['/features/movies/', '/features/destinations/', INSTALL, `${OPERATOR}operations/health-and-metrics/`]) {
    await page.goto(path);
    const right = await page.locator('.manual-breadcrumb').evaluate((trail) => {
      const steps = [...trail.querySelectorAll<HTMLElement>('*')];
      const sizes = steps.map((step) => parseFloat(getComputedStyle(step).fontSize) * 2);
      steps.forEach((step, position) => { step.style.fontSize = `${sizes[position]}px`; });
      return Math.max(...steps.map((step) => step.getBoundingClientRect().right));
    });
    expect(right, path).toBeLessThanOrEqual(367);
  }
});

test('on a phone each step of the trail stands whole on one line, with its slash, and breaks at the same place in every font', async ({ browser, baseURL }) => {
  const paths = [
    INSTALL, SCAN, `${OPERATOR}getting-started/migrating-from-plex/`, `${OPERATOR}workers/worker-deployment/`, `${OPERATOR}media/video-transcoding/`,
    `${OPERATOR}operations/health-and-metrics/`, `${OPERATOR}maintenance/backup-and-recovery/`, `${DEVELOPER}development/native-client/`,
    `${DEVELOPER}testing/equalizer-qualification/`, '/design-system/iconography/', '/typography/', '/licensing/', '/features/destinations/', '/features/developers/',
  ];
  const trails = async (fallback: boolean) => {
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true });
    try {
      if (fallback) await context.route('**/assets/site/fonts/geist*', (route) => route.abort());
      const page = await context.newPage();
      const found: Record<string, number[][]> = {};
      for (const path of paths) {
        await page.goto(path);
        for (const width of [430, 412, 393, 390, 375, 360, 320]) {
          await page.setViewportSize({ width, height: 844 });
          found[`${width} ${path}`] = await page.evaluate(async () => {
            await document.fonts.ready;
            return [...document.querySelectorAll('.manual-breadcrumb li')].map((step) => {
              const { left, top, right, height } = step.getBoundingClientRect();
              return [left, top, right, height].map(Math.round);
            });
          });
        }
      }
      return found;
    } finally {
      await context.close();
    }
  };
  const [geist, fallback] = await Promise.all([trails(false), trails(true)]);
  for (const [place, steps] of Object.entries(geist)) {
    const width = Number(place.split(' ')[0]);
    for (const [position, [left, top, right, height]] of steps.entries()) {
      expect(height, `${place}: step ${position + 1} takes one line`).toBeLessThanOrEqual(45);
      expect(right, place).toBeLessThanOrEqual(width - 23);
      const other = fallback[place][position];
      expect([Math.abs(other[0] - left) < 8, other[1]], `${place}: step ${position + 1} stays where it is when the fonts arrive`).toEqual([true, top]);
    }
    expect(new Set(steps.map(([, top]) => top)).size, `${place}: the trail takes at most three lines`).toBeLessThanOrEqual(3);
  }
});

test('a window too low for the header has no bar that stays either', async ({ page }) => {
  await page.setViewportSize({ width: 740, height: 340 });
  await page.goto(`${INSTALL}#prerequisites`);
  await expect(page.locator('#prerequisites')).toBeInViewport({ ratio: 1 });
  await expect(bar(page)).not.toBeInViewport();
});

test.describe('without JavaScript', () => {
  test.use({ javaScriptEnabled: false });

  test('the list of sections opens in its place and its links lead to their sections', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(INSTALL);
    await bar(page).locator('summary').press('Enter');
    const link = bar(page).getByRole('link', { name: 'Prerequisites' });
    await expect(link).toBeVisible();
    await link.press('Enter');
    await expect(page).toHaveURL(/#prerequisites$/);
    const gap = await page.locator('#prerequisites').evaluate((heading) => heading.getBoundingClientRect().top - document.querySelector('.site-header')!.getBoundingClientRect().bottom);
    expect(gap, 'The open list does not cover the section').toBeGreaterThanOrEqual(8);
    await expect(bar(page)).not.toBeInViewport();
  });
});

for (const [name, options, least] of [
  ['a mouse', { viewport: { width: 1440, height: 900 } }, 24],
  ['a finger on a wide tablet', { viewport: { width: 1366, height: 1024 }, hasTouch: true, isMobile: true }, 44],
  ['a finger on a tablet', { viewport: { width: 820, height: 1180 }, hasTouch: true, isMobile: true }, 44],
  ['a finger on a phone', { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true }, 44],
] as const) {
  test(`the ways through the manual are at least ${least} px high for ${name}`, async ({ browser, baseURL }) => {
    const context = await browser.newContext({ ...options, baseURL, ignoreHTTPSErrors: true });
    try {
      const page = await context.newPage();
      for (const path of [SCAN, SETTINGS, '/bac/', '/design-system/color/', '/deploy/']) {
        await page.goto(path);
        const small = await page.evaluate((least) => {
          for (const details of document.querySelectorAll<HTMLDetailsElement>('.chapter-navigation, .section-bar')) details.open = true;
          return [...document.querySelectorAll('.chapter-sidebar :is(a, button, summary), .section-navigation a, .section-bar summary, .manual-breadcrumb a, .manual-pager a, .manual-source a')]
            .filter((element) => element.checkVisibility() && element.getBoundingClientRect().height < least)
            .map((element) => `${element.textContent!.trim()} ${element.getBoundingClientRect().height}`);
        }, least);
        expect(small, path).toEqual([]);
      }
    } finally {
      await context.close();
    }
  });
}

test('in forced colors only the current entry carries its line', async ({ page }) => {
  await page.emulateMedia({ forcedColors: 'active' });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`${SETTINGS}#email-language`);
  await expect(page.locator('.section-navigation-desktop a[aria-current="location"]')).toHaveText('Email language');
  const marks = await page.evaluate(() => {
    const line = (element: Element) => {
      const style = getComputedStyle(element);
      return `${style.outlineStyle} ${style.borderLeftWidth} ${style.borderLeftColor}`;
    };
    const lines = (selector: string) => [...new Set([...document.querySelectorAll(selector)].map(line))];
    return {
      sidebar: [lines('.chapter-list a[aria-current="page"]'), lines('.chapter-list a:not([aria-current])')],
      sections: [lines('.section-navigation-desktop a[aria-current]'), lines('.section-navigation-desktop a:not([aria-current])')],
    };
  });
  for (const [current, others] of [marks.sidebar, marks.sections]) {
    expect(current).toHaveLength(1);
    expect(others).toHaveLength(1);
    expect(others).not.toEqual(current);
  }
});

test('the disclosures of the manual carry the arrow of the header', async ({ page }) => {
  await page.setViewportSize({ width: 1024, height: 900 });
  await page.goto(SCAN);
  const arrows = await page.evaluate(() => {
    const arrow = (element: Element) => {
      const style = getComputedStyle(element, '::after');
      return [style.width, style.height, style.borderRightWidth, style.borderBottomWidth, style.transform].join(' ');
    };
    const of = (selector: string) => [...new Set([...document.querySelectorAll(selector)].filter((element) => element.checkVisibility()).map(arrow))];
    return {
      closed: of('.site-header details:not([open]) > summary'), open: of('.chapter-sidebar details[open] > summary'),
      sidebar: of('.chapter-sidebar details:not([open]) > summary'), bar: of('.section-bar > summary'),
      markers: [...document.querySelectorAll('.chapter-sidebar summary, .section-bar > summary')].filter((summary) => getComputedStyle(summary).listStyleType !== 'none').length,
    };
  });
  expect(arrows.closed).toHaveLength(1);
  expect(arrows.sidebar).toEqual(arrows.closed);
  expect(arrows.bar).toEqual(arrows.closed);
  expect(arrows.open).toHaveLength(1);
  expect(arrows.open).not.toEqual(arrows.closed);
  expect(arrows.markers, 'No disclosure shows the mark of the browser as well').toBe(0);
});
