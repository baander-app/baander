import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test as base, expect, type Page } from '@playwright/test';
import { openMenuPanel } from './site-menu';
import { openSearch } from './site-search';

const test = base.extend<{ outbound: string[] }>({
  outbound: [async ({ context, baseURL }, use) => {
    const outbound: string[] = [];
    await context.route('**/*', async (route) => {
      const url = route.request().url();
      if (new URL(url).origin !== new URL(baseURL!).origin) {
        outbound.push(url);
        await route.abort();
      } else {
        await route.continue();
      }
    });
    await use(outbound);
    expect(outbound, 'The static site must load without external services').toEqual([]);
  }, { auto: true }],
});

for (const viewport of [{ width: 1440, height: 1000 }, { width: 390, height: 844 }]) {
  for (const colorScheme of ['light', 'dark'] as const) {
    test(`${viewport.width}px ${colorScheme}: homepage and wide manual remain contained`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.emulateMedia({ colorScheme });
      for (const path of ['/', '/docs/operator-guide/getting-started/', '/docs/developer-guide/development/database-naming/']) {
        const response = await page.goto(path);
        expect(response?.status()).toBe(200);
        await expect(page.locator('main h1')).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
      }
    });
  }
}

test('pages set their text in the self-hosted Geist faces', async ({ page }) => {
  const typography = async (selector: string) => {
    await page.evaluate(() => document.fonts.ready);
    return page.evaluate((selector) => ({
      family: getComputedStyle(document.querySelector(selector)!).fontFamily,
      loaded: [...document.fonts].filter((face) => face.status === 'loaded').map((face) => face.family.replaceAll('"', '')),
    }), selector);
  };
  await page.goto('/');
  const home = await typography('body');
  expect(home.family).toMatch(/^"Geist Variable",/);
  expect(home.loaded).toContain('Geist Variable');
  await page.goto('/docs/developer-guide/testing/');
  const code = await typography('.manual-article code');
  expect(code.family).toMatch(/^"Geist Mono Variable",/);
  expect(code.loaded).toContain('Geist Mono Variable');
  await page.goto('/bac/');
  const codec = await typography('.bac-method code');
  expect(codec.family, 'Code outside the manual uses the mono stack too').toMatch(/^"Geist Mono Variable",/);
  expect(codec.loaded).toContain('Geist Mono Variable');
});

test('one click from any page leads to the installation, whose guide goes on from there', async ({ page }) => {
  await page.goto('/');
  await expect(page.getByRole('contentinfo').getByRole('link', { name: 'Source', exact: true }))
    .toHaveAttribute('href', 'https://github.com/baander-app/baander');
  await page.getByRole('banner').getByRole('link', { name: 'Install', exact: true }).click();
  await expect(page).toHaveURL(/\/getting-started\/installation\/#one-command-install$/);
  await expect(page.locator('#one-command-install')).toBeInViewport();
  await expect(page.locator('main')).toContainText('curl -fsSL https://baander.app/install.sh | bash');
  const chapters = page.getByRole('navigation', { name: 'Manual chapters', exact: true });
  await chapters.getByRole('link', { name: 'System Requirements', exact: true }).click();
  await expect(page.locator('main h1')).toContainText('System Requirements');
});

test('chapters fold out as collapsible categories in the manual navigation', async ({ page }) => {
  const chapters = page.getByRole('navigation', { name: 'Manual chapters' });
  const fold = chapters.locator('.chapter-fold details').filter({ has: page.locator('summary', { hasText: 'Bounded Contexts' }) });
  const testingFold = chapters.locator('.chapter-fold details').filter({ has: page.locator('summary', { hasText: 'Testing' }) });
  const archFold = chapters.locator('.chapter-fold details').filter({ has: page.locator('summary', { hasText: 'System Architecture' }) });
  await page.goto('/docs/developer-guide/contexts/auth/');
  await expect(fold).toHaveAttribute('open', '');
  await expect(testingFold).not.toHaveAttribute('open', '');
  await expect(archFold).not.toHaveAttribute('open', '');
  await expect(fold.getByRole('link', { name: 'Auth', exact: true })).toHaveAttribute('aria-current', 'page');
  await expect(fold.getByRole('link', { name: 'Overview', exact: true })).toHaveAttribute('href', '/docs/developer-guide/contexts/');
  expect(await fold.getByRole('link').count()).toBe(31);
  await page.goto('/docs/developer-guide/testing/');
  await expect(fold).not.toHaveAttribute('open', '');
  await expect(testingFold).toHaveAttribute('open', '');
  await expect(testingFold.getByRole('link', { name: 'Overview', exact: true })).toHaveAttribute('aria-current', 'page');
  await expect(testingFold.getByRole('link')).toHaveCount(27);
  await page.goto('/docs/developer-guide/architecture/overview/');
  await expect(fold).not.toHaveAttribute('open', '');
  await expect(testingFold).not.toHaveAttribute('open', '');
  await expect(archFold).toHaveAttribute('open', '');
  await expect(archFold.getByRole('link', { name: 'Architecture Overview', exact: true })).toHaveAttribute('aria-current', 'page');
  await expect(chapters.locator('.chapter-group > ul > li > a[href^="/docs/developer-guide/contexts/"]')).toHaveCount(0);
  const summary = fold.locator('summary');
  await summary.focus();
  await summary.press('Enter');
  await expect(fold).toHaveAttribute('open', '');
  await fold.getByRole('link', { name: 'Catalog', exact: true }).click();
  await expect(page).toHaveURL(/\/docs\/developer-guide\/contexts\/catalog\/$/);
  await expect(fold).toHaveAttribute('open', '');
  const sizes = await chapters.evaluate((nav) => {
    const size = (selector: string) => parseFloat(getComputedStyle(nav.querySelector(selector)!).fontSize);
    return { chapter: size('.chapter-group > ul > li > a'), fold: size('.chapter-fold summary'), page: size('.chapter-fold li a') };
  });
  expect(sizes.fold, 'A fold-out chapter matches its sibling chapters').toBe(sizes.chapter);
  expect(sizes.page, 'Pages inside a fold-out are not larger than the chapter line').toBeLessThanOrEqual(sizes.fold);
});

test('CLI commands fold out by section and the sidebar reveals the current command', async ({ page }) => {
  const chapters = page.getByRole('navigation', { name: 'Manual chapters' });
  const fold = chapters.locator('.chapter-fold details').filter({ has: page.locator('summary', { hasText: 'CLI Commands' }) });
  await page.goto('/docs/operator-guide/getting-started/');
  await expect(fold).not.toHaveAttribute('open', '');
  await page.goto('/docs/operator-guide/commands/app-user-enable/');
  await expect(fold).toHaveAttribute('open', '');
  await expect(fold.locator('.chapter-fold-label', { hasText: 'Auth & Users' })).toBeVisible();
  const current = fold.getByRole('link', { name: 'app:user:enable', exact: true });
  await expect(current).toHaveAttribute('aria-current', 'page');
  expect(await page.evaluate(() => scrollY), 'Revealing the link scrolls only the sidebar').toBe(0);
  await expect(current).toBeInViewport();
});

test('the sitemap lists every published page at its canonical URL and robots.txt points to it', async ({ page }) => {
  // Requests run inside the page because the routed test origin resolves only in the browser.
  await page.goto('/');
  const result = await page.evaluate(async () => {
    const sitemap = await fetch('/sitemap.xml');
    const body = await sitemap.text();
    const locations = [...body.matchAll(/<loc>([^<]+)<\/loc>/g)].map((match) => match[1]);
    const lastModified = [...body.matchAll(/<lastmod>([^<]+)<\/lastmod>/g)].map((match) => match[1]);
    const pages = await Promise.all(locations.map(async (location) => {
      const response = await fetch(new URL(location).pathname, { redirect: 'manual' });
      const html = await response.text();
      const head = new DOMParser().parseFromString(html, 'text/html');
      return {
        location, status: response.status, canonical: html.includes(`<link rel="canonical" href="${location}">`),
        title: head.title, description: head.querySelector('meta[name="description"]')?.getAttribute('content') ?? '',
        icons: [...head.querySelectorAll('link[rel~="icon"]')].map((link) => link.getAttribute('href')),
      };
    }));
    const robots = await fetch('/robots.txt');
    const favicon = await fetch('/assets/site/favicon.svg');
    return {
      status: sitemap.status, type: sitemap.headers.get('content-type'), locations, lastModified, pages,
      favicon: { status: favicon.status, body: await favicon.text() },
      robots: { status: robots.status, body: await robots.text() },
    };
  });
  expect(result.status).toBe(200);
  expect(result.type).toMatch(/xml/);
  expect(result.locations.length).toBeGreaterThan(200);
  expect(result.locations).toEqual(expect.arrayContaining(['https://baander.app/', 'https://baander.app/bac/', 'https://baander.app/typography/', 'https://baander.app/docs/developer-guide/contexts/']));
  expect(result.locations).not.toContain('https://baander.app/baac/');
  expect(result.locations.some((location) => location.endsWith('404.html'))).toBe(false);
  for (const value of result.lastModified) expect(Number.isNaN(Date.parse(value)), value).toBe(false);
  for (const listed of result.pages) expect(listed, listed.location).toMatchObject({ status: 200, canonical: true });
  const repeated = (values: string[]) => values.filter((value, index) => values.indexOf(value) !== index);
  expect(repeated(result.pages.map((listed) => listed.title)), 'Every listed page has its own title').toEqual([]);
  expect(repeated(result.pages.map((listed) => listed.description)), 'Every listed page has its own description').toEqual([]);
  for (const listed of result.pages) expect(listed.description.length, listed.location).toBeLessThanOrEqual(160);
  // The site icon is the cassette mark drawn for 16 to 32 pixels, not the full-detail logo.
  for (const listed of result.pages) expect(listed.icons, listed.location).toEqual(['/assets/site/favicon.svg']);
  expect(result.favicon.status).toBe(200);
  expect(result.favicon.body).toContain('simplified for 16-32px');
  expect(result.robots.status).toBe(200);
  expect(result.robots.body).toContain('Sitemap: https://baander.app/sitemap.xml');
});

for (const width of [1440, 390]) {
  test(`${width}px: focus rings in the scrolling manual sidebar are not clipped`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/docs/operator-guide/getting-started/');
    const targets = [
      ...(width === 390 ? [] : [page.getByRole('button', { name: 'Search the manuals' })]),
      page.getByRole('navigation', { name: 'Manual chapters' }).getByRole('link', { name: 'Installation', exact: true }),
    ];
    // On a phone the chapters start closed.
    if (width === 390) await page.locator('.chapter-navigation > summary').press('Enter');
    for (const target of targets) {
      await target.focus();
      const ring = await target.evaluate((element) => {
        const style = getComputedStyle(element);
        const reach = parseFloat(style.outlineWidth) + parseFloat(style.outlineOffset);
        const box = element.getBoundingClientRect();
        const clip = element.closest('.chapter-sidebar')!.getBoundingClientRect();
        return { outline: style.outlineStyle, ringLeft: box.left - reach, clipLeft: clip.left };
      });
      expect(ring.outline).not.toBe('none');
      expect(ring.ringLeft, 'The focus ring starts inside the sidebar clip').toBeGreaterThanOrEqual(ring.clipLeft);
    }
  });
}

test('manual pages describe themselves to search engines and link previews', async ({ page }) => {
  await page.goto('/docs/operator-guide/commands/app-user-enable/');
  await expect(page).toHaveTitle('app:user:enable — CLI Commands — Bånder');
  const head = await page.evaluate(() => {
    const content = (selector: string) => document.querySelector(selector)?.getAttribute('content') ?? null;
    return {
      canonical: document.querySelector('link[rel="canonical"]')?.getAttribute('href'),
      ogUrl: content('meta[property="og:url"]'), ogTitle: content('meta[property="og:title"]'),
      ogImage: content('meta[property="og:image"]'), twitter: content('meta[name="twitter:card"]'),
      description: content('meta[name="description"]'),
      graph: JSON.parse(document.querySelector('script[type="application/ld+json"]')!.textContent!)['@graph'],
      crumbs: [...document.querySelectorAll('nav[aria-label="Breadcrumb"] a')].map((link) => link.textContent),
    };
  });
  expect(head.canonical).toBe('https://baander.app/docs/operator-guide/commands/app-user-enable/');
  expect(head.ogUrl).toBe(head.canonical);
  expect(head.ogTitle).toBe(await page.title());
  expect(head.twitter).toBe('summary_large_image');
  expect(head.description).toMatch(/^Enable a user account that was disabled with app:user:disable/);
  expect(head.graph.map((node: { '@type': string }) => node['@type'])).toEqual(['TechArticle', 'BreadcrumbList']);
  const listed = head.graph[1].itemListElement.map((item: { name: string }) => item.name);
  expect(listed).toEqual([...head.crumbs, 'app:user:enable']);
  expect(head.crumbs).toEqual(['Bånder', 'Operator manual', 'CLI Commands']);
  const card = await page.evaluate(async (url) => {
    const image = new Image();
    image.src = new URL(url!).pathname;
    await image.decode();
    return [image.naturalWidth, image.naturalHeight];
  }, head.ogImage);
  expect(card).toEqual([1200, 630]);
});

test('keyboard focus and enlarged text preserve access to chapters and search', async ({ page }) => {
  await page.goto('/docs/operator-guide/getting-started/');
  await page.keyboard.press('Tab');
  await expect(page.getByRole('link', { name: 'Skip to content' })).toBeFocused();
  expect(await page.locator(':focus').evaluate((element) => getComputedStyle(element).outlineStyle)).not.toBe('none');
  const search = page.getByRole('banner').getByRole('button', { name: 'Search', exact: true });
  for (let step = 0; step < 12 && !await search.evaluate((element) => element === document.activeElement); step++) {
    await page.keyboard.press('Tab');
  }
  await expect(search).toBeFocused();
  await page.keyboard.press('Enter');
  const field = page.getByRole('searchbox', { name: 'Search Bånder' });
  await expect(field).toBeFocused();
  await page.setViewportSize({ width: 720, height: 900 });
  await page.addStyleTag({ content: 'html { font-size: 200%; }' });
  await expect(field).toBeInViewport({ ratio: 1 });
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
});

for (const path of ['/', '/features/', '/bac/', '/deploy/', '/not-a-public-page/']) {
  test(`${path}: the search loads when it is opened, finds a feature and a manual page, and gives the focus back`, async ({ page }) => {
    const requested: string[] = [];
    page.on('request', (request) => requested.push(new URL(request.url()).pathname));
    await page.goto(path);
    await page.waitForLoadState('networkidle');
    const search = (file: string) => /^\/(?:pagefind\/|assets\/site\/search\.)/.test(file);
    expect(requested.filter(search), 'Nothing of the search loads with the page').toEqual([]);
    const field = await openSearch(page);
    await field.fill('equalizer');
    const results = page.locator('#manual-search-results');
    const feature = results.locator('li').filter({ has: page.locator('a[href="/features/equalizer/"]') });
    await expect(feature.locator('.search-context')).toHaveText('Features');
    await expect(feature.getByRole('link', { name: 'Equalizer', exact: true })).toBeVisible();
    await field.fill('scanning');
    await expect(results.locator('a[href^="/docs/"]').first()).toBeVisible();
    await page.getByRole('dialog').getByRole('button', { name: 'Close' }).click();
    await expect(page.getByRole('dialog')).toBeHidden();
    await expect(page.getByRole('banner').getByRole('button', { name: 'Search', exact: true })).toBeFocused();
  });
}

test('the search opens over the page without moving it, and a click outside closes it', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/docs/operator-guide/');
  const place = () => page.locator('main h1').evaluate((element) => element.getBoundingClientRect().left);
  const before = await place();
  await page.getByRole('button', { name: 'Search the manuals' }).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  expect(await place()).toBe(before);
  await page.mouse.click(20, 700);
  await expect(page.getByRole('dialog')).toBeHidden();
});

test('real Pagefind results include shareable sections and keyboard navigation', async ({ page }) => {
  await page.goto('/docs/');
  const input = await openSearch(page);
  await input.fill('scanning');
  const results = page.locator('#manual-search-results');
  await expect(results).toBeVisible();
  await expect(results).toContainText(/library/i);
  const section = results.locator('a.search-section[href*="#"]').first();
  await expect(section).toBeVisible();
  await input.press('ArrowDown');
  await expect(results.locator('a').first()).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(input).toBeFocused();
  const href = await section.getAttribute('href');
  await section.click();
  await expect(page).toHaveURL(new RegExp(`${href!.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}$`));
  const fragment = decodeURIComponent(new URL(page.url()).hash.slice(1));
  await expect(page.locator(`[id="${fragment}"]`)).toBeInViewport();
});

test('search results carry the label of the page they come from', async ({ page }) => {
  await page.goto('/docs/');
  const input = await openSearch(page);
  const results = page.locator('#manual-search-results');
  await input.fill('Source timestamp origin');
  const concepts = results.locator('li').filter({ has: page.locator('a[href="/concepts/"]') });
  await expect(concepts.locator('.search-context')).toHaveText('Concepts');
  await expect(concepts.locator('a.search-section[href="/concepts/#source-timestamp-origin"]')).toBeVisible();

  await input.fill('scanning');
  await expect(results).toBeVisible();
  const labels = await results.locator('li').evaluateAll((items) => items.map((item) => ({
    url: item.querySelector<HTMLAnchorElement>('a')!.getAttribute('href')!,
    label: item.querySelector('.search-context')!.textContent,
  })));
  const guides = labels.filter(({ url }) => /^\/docs\/(operator|developer)-guide\//.test(url));
  expect(guides.map(({ url }) => url.split('/')[2])).toEqual(expect.arrayContaining(['operator-guide', 'developer-guide']));
  for (const { url, label } of guides) {
    expect(label, url).toBe(url.startsWith('/docs/operator-guide/') ? 'Operator guide' : 'Developer guide');
  }
});

test('the preset comparison scrolls inside its own focusable region on a phone', async ({ page }) => {
  await page.setViewportSize({ width: 320, height: 800 });
  await page.goto('/deploy/');
  const region = page.getByRole('region', { name: 'Size settings of the example presets' });
  await region.focus();
  await expect(region).toBeFocused();
  expect(await region.evaluate((element) => element.scrollWidth > element.clientWidth)).toBe(true);
  await page.keyboard.press('ArrowRight');
  await expect.poll(() => region.evaluate((element) => element.scrollLeft)).toBeGreaterThan(0);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
});

test('unmatched and empty queries have distinct states', async ({ page }) => {
  await page.goto('/docs/');
  const input = await openSearch(page);
  // An invented word is no reliable miss: Pagefind answers a word it lacks with the longest indexed
  // word that begins it ("cardboard" finds "card"), searching only the index chunks the query
  // loads, and leaves out a query word that still matches nothing, so the outcome moves with
  // unrelated edits to the manuals. No indexed word contains ASCII punctuation other than the
  // underscore, so a word that starts with a tilde matches nothing.
  await input.fill('~xylophone');
  await expect(page.getByRole('status')).toContainText('No matches');
  await expect(page.locator('#manual-search-results')).toBeHidden();
  await input.fill('');
  await expect(page.getByRole('status')).toHaveText('Search the features and both manuals.');
  await expect(page.locator('#manual-search-results')).toHaveAttribute('aria-busy', 'false');
});

test('unavailable search leaves chapter navigation usable', async ({ page }) => {
  await page.route('**/pagefind/pagefind.js', (route) => route.abort());
  await page.goto('/docs/');
  await (await openSearch(page)).fill('scanning');
  await expect(page.getByRole('status')).toContainText('Search is unavailable');
  await page.keyboard.press('Escape');
  if (await page.getByRole('dialog').isVisible()) await page.keyboard.press('Escape');
  await page.getByRole('navigation', { name: 'Manual chapters', exact: true }).getByRole('link', { name: "Part I — Operator's Guide", exact: true }).click();
  await expect(page.locator('main h1')).toContainText("Operator's Guide");
});

test('late real index load cannot restore results after query is cleared', async ({ page }) => {
  let release!: () => void;
  let intercepted!: () => void;
  const waiting = new Promise<void>((resolve) => { intercepted = resolve; });
  const gate = new Promise<void>((resolve) => { release = resolve; });
  await page.route('**/pagefind/pagefind.js', async (route) => {
    intercepted();
    await gate;
    await route.continue();
  });
  await page.goto('/docs/');
  const input = await openSearch(page);
  await input.fill('scanning');
  await waiting;
  await input.fill('');
  const loaded = page.waitForResponse('**/pagefind/pagefind.js');
  release();
  await loaded;
  await expect(page.getByRole('status')).toHaveText('Search the features and both manuals.');
  await expect(page.locator('#manual-search-results')).toBeHidden();
  await input.fill('scanning');
  await expect(page.locator('#manual-search-results')).toBeVisible();
});

test('manual remains readable and navigable with JavaScript disabled', async ({ browser, baseURL }) => {
  const context = await browser.newContext({ javaScriptEnabled: false, baseURL });
  await context.route('**/*', (route) => new URL(route.request().url()).origin === new URL(baseURL!).origin ? route.continue() : route.abort());
  try {
    const page = await context.newPage();
    await page.goto('/docs/operator-guide/getting-started/');
    await expect(page.locator('main h1')).toBeVisible();
    await expect(page.getByRole('button', { name: /Search/ })).toHaveCount(0);
    await expect(page.getByRole('searchbox')).toHaveCount(0);
    await page.getByRole('navigation', { name: 'Manual chapters', exact: true }).getByRole('link', { name: 'Installation', exact: true }).click();
    await expect(page.locator('main h1')).toContainText('Installation');
  } finally {
    await context.close();
  }
});

const manualWithSections = '/docs/operator-guide/getting-started/installation/';

for (const [path, disclosure] of [
  [manualWithSections, true],
  ['/deploy/', true],
  ['/typography/', false],
  ['/bac/', false],
] as const) {
  test(`section navigation moves between the right column and inline on ${path}`, async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(path);
    const navigation = page.getByRole('navigation', { name: 'On this page' });
    const content = page.locator('.manual-main, .section-page-content');
    const summary = page.locator('summary').filter({ hasText: /^On this page$/ });
    await expect(navigation).toHaveCount(1);
    const [column, article] = await Promise.all([navigation.boundingBox(), content.boundingBox()]);
    expect(column!.x).toBeGreaterThan(article!.x + article!.width);
    const links = await navigation.getByRole('link').allTextContents();
    expect(links.length).toBeGreaterThan(0);

    for (const width of [1279, 320]) {
      await page.setViewportSize({ width, height: 900 });
      if (disclosure) {
        await summary.click();
      }
      await expect(navigation).toHaveCount(1);
      await expect(navigation.getByRole('link')).toHaveText(links);
      const [inline, body] = await Promise.all([navigation.boundingBox(), content.boundingBox()]);
      expect(inline!.x).toBeGreaterThanOrEqual(body!.x);
      expect(inline!.x + inline!.width).toBeLessThanOrEqual(body!.x + body!.width);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
      if (disclosure) {
        await summary.click();
      }
    }
  });
}

test('section navigation stays in view and keeps the last link reachable on a short desktop', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 240 });
  await page.goto(manualWithSections);
  const navigation = page.getByRole('navigation', { name: 'On this page' });
  await page.evaluate(() => window.scrollTo(0, 500));
  await expect(navigation).toBeInViewport({ ratio: 1 });
  const links = navigation.getByRole('link');
  await links.first().focus();
  const start = await page.evaluate(() => window.scrollY);
  const linkCount = await links.count();
  for (let index = 1; index < linkCount; index++) {
    await page.keyboard.press('Tab');
  }
  await expect(links.last()).toBeFocused();
  await expect(links.last()).toBeInViewport({ ratio: 0.99 });
  await expect(links.last()).toHaveCSS('outline-style', 'solid');
  await expect(links.last()).toHaveCSS('outline-offset', '-3px');
  expect(await navigation.evaluate((element) => element.scrollTop)).toBeGreaterThan(0);
  expect(await page.evaluate(() => window.scrollY)).toBe(start);
});

test.describe('section navigation without JavaScript', () => {
  test.use({ javaScriptEnabled: false });

  test('section navigation links work by keyboard at both widths', async ({ page }) => {
    for (const width of [1440, 390]) {
      await page.setViewportSize({ width, height: 900 });
      await page.goto(manualWithSections);
      const navigation = page.getByRole('navigation', { name: 'On this page' });
      if (width === 390) {
        await expect(navigation).toHaveCount(0);
        await page.locator('summary').filter({ hasText: /^On this page$/ }).press('Enter');
      }
      const link = navigation.getByRole('link', { name: 'Installation', exact: true });
      await link.press('Enter');
      await expect(page).toHaveURL(/#installation-1$/);
      await expect(page.locator('h2#installation-1')).toBeInViewport();
    }
  });
});

async function scrollPastSection(page: Page, id: string) {
  await page.locator(`[id="${id}"]`).evaluate((target) => {
    const top = target.getBoundingClientRect().top;
    const offset = Number.parseFloat(getComputedStyle(document.documentElement).scrollPaddingTop);
    window.scrollBy(0, top - offset + 12);
  });
}

test('section navigation follows the reading position in both directions', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/bac/');
  const initialUrl = page.url();
  const navigation = page.getByRole('navigation', { name: 'On this page' });
  const current = navigation.locator('a[aria-current="location"]');
  await expect(current).toHaveCount(0);

  for (const id of ['integration', 'quality', 'throughput', 'quality']) {
    await scrollPastSection(page, id);
    await expect(current).toHaveCount(1);
    await expect(current).toHaveAttribute('href', `#${id}`);
  }
  await expect(page).toHaveURL(initialUrl);

  await page.evaluate(() => window.scrollBy(0, 300));
  await page.setViewportSize({ width: 960, height: 900 });
  await expect(current).toHaveAttribute('href', '#quality');
  await page.evaluate(() => window.scrollTo(0, 0));
  await expect(current).toHaveCount(0);
});

test('section navigation keeps inline links from moving the article when the active label gets heavier', async ({ page }) => {
  await page.setViewportSize({ width: 500, height: 900 });
  await page.goto('/typography/');
  await page.evaluate(() => document.fonts.ready);
  const navigation = page.getByRole('navigation', { name: 'On this page' });
  const width = await navigation.locator('ul').evaluate((list) => {
    const links = [...list.querySelectorAll('a')];
    const labels = links.reduce((sum, link) => sum + link.getBoundingClientRect().width, 0);
    const gaps = (links.length - 1) * Number.parseFloat(getComputedStyle(list).columnGap);
    return Math.ceil(window.innerWidth - list.clientWidth + labels + gaps);
  });
  await page.setViewportSize({ width, height: 900 });
  const before = await navigation.evaluate((element) => element.getBoundingClientRect().height);

  await scrollPastSection(page, 'scripts');
  await page.evaluate(() => window.scrollBy(0, 150));
  await expect(navigation.getByRole('link', { name: 'Scripts' })).toHaveAttribute('aria-current', 'location');
  expect(await navigation.evaluate((element) => element.getBoundingClientRect().height)).toBe(before);
});

test('section navigation selects native fragments and follows browser history', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  const navigation = page.getByRole('navigation', { name: 'On this page' });
  const current = navigation.locator('a[aria-current="location"]');
  await page.goto('/deploy/#example-presets');
  await expect(current).toHaveAttribute('href', '#example-presets');
  await expect(page.getByRole('heading', { name: 'Example presets compared' })).toBeInViewport();

  await page.goto('/typography/#glyph-forms');
  await expect(current).toHaveAttribute('href', '#glyph-forms');
  const rules = navigation.getByRole('link', { name: 'Script rules' });
  await rules.click();
  await expect(current).toHaveAttribute('href', '#script-rules');
  await expect(page).toHaveURL(/#script-rules$/);

  await page.goBack();
  await expect(current).toHaveAttribute('href', '#glyph-forms');
  await expect(page).toHaveURL(/#glyph-forms$/);
  await page.goForward();
  await expect(current).toHaveAttribute('href', '#script-rules');
  await expect(page).toHaveURL(/#script-rules$/);

  await scrollPastSection(page, 'scripts');
  await expect(current).toHaveAttribute('href', '#scripts');
  await expect(page).toHaveURL(/#script-rules$/);
  await rules.click();
  await expect(current).toHaveAttribute('href', '#script-rules');
  await expect(page.locator('#script-rules')).toBeInViewport();
});

test('section navigation selects the last section when the page ends before it reaches the reading position', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 });
  await page.goto(manualWithSections);
  const initialUrl = page.url();
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  expect(await page.locator('#whats-next').evaluate((target) => (
    target.getBoundingClientRect().top - Number.parseFloat(getComputedStyle(document.documentElement).scrollPaddingTop)
  ))).toBeGreaterThan(1);
  const navigation = page.getByRole('navigation', { name: 'On this page' });
  await expect(navigation.locator('a[aria-current="location"]')).toHaveAttribute('href', '#whats-next');
  await expect(page).toHaveURL(initialUrl);
});

test('section navigation follows the restored reading position after returning from another page', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/typography/#glyph-forms');
  const navigation = page.getByRole('navigation', { name: 'On this page' });
  const current = navigation.locator('a[aria-current="location"]');
  await expect(current).toHaveAttribute('href', '#glyph-forms');
  await scrollPastSection(page, 'script-rules');
  await expect(current).toHaveAttribute('href', '#script-rules');

  await page.goto('/bac/');
  await page.goBack();
  await expect(page).toHaveURL(/\/typography\/#glyph-forms$/);
  await expect(page.locator('#script-rules')).toBeInViewport();
  await expect(current).toHaveAttribute('href', '#script-rules');
});

for (const colorScheme of ['light', 'dark'] as const) {
  test(`section navigation marks the current link and keyboard focus in ${colorScheme}`, async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.emulateMedia({ colorScheme });
    await page.goto('/typography/#glyph-forms');
    const navigation = page.getByRole('navigation', { name: 'On this page' });
    const current = navigation.getByRole('link', { name: 'Glyph forms' });
    const next = navigation.getByRole('link', { name: 'Script rules' });
    await expect(current).toHaveAttribute('aria-current', 'location');
    const activeColor = await current.evaluate((element) => getComputedStyle(element).color);
    await expect(current).toHaveCSS('border-left-color', activeColor);
    await expect(current).toHaveCSS('font-weight', '600');
    await expect(next).not.toHaveCSS('border-left-color', activeColor);
    await next.focus();
    await expect(next).toHaveCSS('outline-style', 'solid');
    await expect(current).toHaveAttribute('aria-current', 'location');
  });
}

test('the codec page address from before the rename redirects permanently to /bac/', async ({ page }) => {
  for (const path of ['/baac', '/baac/']) {
    const response = await page.goto(path);
    const redirect = await response?.request().redirectedFrom()?.response();
    expect(redirect?.status(), path).toBe(308);
    expect(redirect?.headers().location, path).toBe('/bac/');
    expect(response?.status(), path).toBe(200);
    await expect(page).toHaveURL(/\/bac\/$/);
  }
  const below = await page.goto('/baac/anything');
  expect(below?.status()).toBe(404);
  await expect(page.getByRole('heading', { name: /not found/i })).toBeVisible();
});

test('unknown and private paths return 404; chapter URLs canonicalize', async ({ page }) => {
  for (const path of ['/not-a-public-page/', '/.env', '/.vercel/output/config.json', '/scripts/build-website.php', '/docs/../.git/config']) {
    const response = await page.goto(path);
    expect(response?.status(), path).toBe(404);
    await expect(page.getByRole('heading', { name: /not found/i })).toBeVisible();
  }
  for (const path of ['/docs/operator-guide/getting-started', '/docs/operator-guide/getting-started/index.html']) {
    await page.goto(path);
    await expect(page).toHaveURL(/\/docs\/operator-guide\/getting-started\/$/);
  }
});

/** The families the site bundles, as the font files name themselves; a variable font may add its default instance. */
const BUNDLED_FAMILY = /^(?:Geist|Geist Mono|Noto Sans(?: Mono| Thai| Myanmar| SC| TC| JP| KR)?)(?: Thin)?$/;
const HAN_FAMILY = /^Noto Sans (?:SC|TC|JP|KR) Variable$/;
/** The site-wide Geist faces declare no unicode-range; their files hold Fontsource's Latin slice. */
const SITE_WIDE_LATIN = 'U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD';

/**
 * Checks the text below the root against the page's declared faces. Each character must fall, along its
 * element's computed family order, to a family with a declared face whose unicode-range covers it, and
 * for rendered text that face must be loaded. A plain `document.fonts.check()` passes when no face
 * covers the character, so the covering family is found first. The faces reached this way are the ones
 * the page's own font stylesheet may declare and the page may request.
 */
async function fontCoverage(page: import('@playwright/test').Page, root: string) {
  return page.evaluate(async ({ root, siteWideLatin }) => {
    for (const details of document.querySelectorAll('details')) details.open = true;
    await new Promise(requestAnimationFrame);
    await document.fonts.ready;
    const ranges = (value: string) => value.split(',').map((part) => {
      const [start, end = start] = part.trim().replace(/^u\+/i, '').split('-');
      return [Number.parseInt(start, 16), Number.parseInt(end, 16)] as const;
    });
    // The metric-matched fallback faces name only installed fonts, so they are not bundled faces
    // and never satisfy a character; only faces that load a bundled file take part.
    const faces = [...document.styleSheets].flatMap((sheet) => [...sheet.cssRules])
      .filter((rule): rule is CSSFontFaceRule => rule instanceof CSSFontFaceRule)
      .flatMap((rule) => {
        const file = /url\("?([^")]+)"?\)/.exec(rule.style.getPropertyValue('src'));
        if (file === null) return [];
        const range = rule.style.getPropertyValue('unicode-range');
        return [{
          family: rule.style.getPropertyValue('font-family').replace(/^"|"$/g, ''),
          file: new URL(file[1], location.href).pathname,
          pageFont: /\/assets\/site\/fonts\/page-[0-9a-f]{16}\.css$/.test(rule.parentStyleSheet?.href ?? ''),
          ranges: ranges(range === '' || /^U\+0-10FFFF$/i.test(range) ? siteWideLatin : range),
        }];
      });
    const reached = new Set<string>();
    const missing = new Set<string>();
    const reach = (stack: string[], character: string) => {
      const code = character.codePointAt(0)!;
      const covering = (name: string) => faces.filter((face) => face.family === name
        && face.ranges.some(([start, end]) => code >= start && code <= end));
      const family = stack.find((name) => covering(name).length > 0);
      for (const face of family === undefined ? [] : covering(family)) reached.add(face.file);
      return family;
    };
    const walker = document.createTreeWalker(document.querySelector(root)!, NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node !== null; node = walker.nextNode()) {
      const element = node.parentElement!;
      if (element.closest('script, style')) continue;
      const style = getComputedStyle(element);
      const stack = style.fontFamily.split(',').map((family) => family.trim().replace(/^"|"$/g, ''));
      const text = node.textContent!.replace(/\s/g, '');
      for (const character of new Set(text)) reach(stack, character);
      const shown = style.textTransform === 'uppercase' ? text.toUpperCase() : text;
      const rendered = element.checkVisibility({ visibilityProperty: true });
      for (const character of new Set(shown)) {
        const family = reach(stack, character);
        if (family === undefined) {
          missing.add(`${character} in "${node.textContent!.trim().slice(0, 60)}" has no bundled face`);
        } else if (rendered && !document.fonts.check(`${style.fontStyle} ${style.fontWeight} ${style.fontSize} "${family}"`, character)) {
          missing.add(`${character} in ${family} is not loaded`);
        }
      }
    }
    const requested = performance.getEntriesByType('resource').map((entry) => new URL(entry.name).pathname)
      .filter((file) => file.endsWith('.woff2'));
    const declared = faces.filter((face) => face.pageFont).map((face) => face.file);
    return {
      missing: [...missing],
      declared,
      declaredUnreached: [...new Set(declared)].filter((file) => !reached.has(file)),
      requestedUnreached: [...new Set(requested)].filter((file) => !reached.has(file)),
    };
  }, { root, siteWideLatin: SITE_WIDE_LATIN });
}

/** The font files the renderer drew each node's text with, as the browser names their families. */
async function renderedFonts(page: import('@playwright/test').Page): Promise<{ familyName: string; isCustomFont: boolean }[]> {
  const session = await page.context().newCDPSession(page);
  await session.send('DOM.enable');
  await session.send('CSS.enable');
  const { root } = await session.send('DOM.getDocument', { depth: -1 });
  const { nodeIds } = await session.send('DOM.querySelectorAll', { nodeId: root.nodeId, selector: 'body, body *' });
  const used: { familyName: string; isCustomFont: boolean }[] = [];
  for (const nodeId of nodeIds) {
    const { fonts } = await session.send('CSS.getPlatformFontsForNode', { nodeId });
    used.push(...fonts.map(({ familyName, isCustomFont }) => ({ familyName, isCustomFont })));
  }
  return used;
}

async function openTypography(page: import('@playwright/test').Page) {
  await page.goto('/typography/');
  await expect(page.getByRole('heading', { level: 1, name: 'Typography' })).toBeVisible();
  await page.evaluate(() => document.fonts.ready.then(() => undefined));
}

/** The computed family order of an element, without quotes. */
function families(page: import('@playwright/test').Page, selector: string): Promise<string[]> {
  return page.locator(selector).evaluate((element) => getComputedStyle(element).fontFamily
    .split(',').map((family) => family.trim().replace(/^"|"$/g, '')));
}

function spacing(page: import('@playwright/test').Page, selector: string) {
  return page.locator(selector).first().evaluate((element) => {
    const style = getComputedStyle(element);
    return {
      letterSpacing: style.letterSpacing === 'normal' ? 0 : Number.parseFloat(style.letterSpacing),
      fontSize: Number.parseFloat(style.fontSize),
      lineHeight: Number.parseFloat(style.lineHeight),
      numerals: style.fontVariantNumeric,
      family: style.fontFamily,
    };
  });
}

test('visitors reach the typography page from the design system and it describes itself', async ({ page }) => {
  await page.goto('/design-system/');
  await page.getByRole('navigation', { name: 'Design system' }).getByRole('link', { name: 'Typography', exact: true }).click();
  await expect(page).toHaveURL(/\/typography\/$/);
  await expect(page).toHaveTitle(/^Typography/);
  await expect((await openMenuPanel(page, 'Resources')).getByRole('link', { name: 'Audio Core', exact: true }))
    .not.toHaveAttribute('aria-current');
  await expect(page.locator('link[rel="canonical"]')).toHaveAttribute('href', 'https://baander.app/typography/');
  await expect(page.locator('meta[property="og:url"]')).toHaveAttribute('content', 'https://baander.app/typography/');
  await expect(page.locator('meta[name="description"]')).toHaveAttribute('content', /Thai, Burmese, Korean, Chinese and Japanese/);
  for (const section of ['Scripts', 'Glyph forms', 'Script rules', 'Type scale']) {
    await expect(page.getByRole('navigation', { name: 'On this page' }).getByRole('link', { name: section, exact: true })).toBeVisible();
  }
  await expect(page.locator('.typography-specimen h3')).toHaveText([
    'Latin and Vietnamese', 'Cyrillic', 'Thai', 'Burmese', 'Korean', 'Simplified Chinese', 'Traditional Chinese', 'Japanese',
  ]);
  await expect(page.locator('.typography-role')).toHaveCount(10);
});

test('the type scale states each role\'s use as the Roles table of the design language does', async ({ page }) => {
  const design = readFileSync(fileURLToPath(new URL('../../DESIGN.md', import.meta.url)), 'utf8');
  const roles = design.slice(design.indexOf('### Roles')).split('\n\n')
    .find((block) => block.startsWith('| Role |'))!
    .split('\n').slice(2)
    .map((row) => row.split('|').map((cell) => cell.trim()))
    .map((cells) => ({ role: cells[1].replaceAll('`', ''), use: cells[cells.length - 2] }));
  expect(roles).toHaveLength(10);
  await openTypography(page);
  for (const { role, use } of roles) {
    await expect(page.locator(`.typography-role[data-role="${role}"] .typography-role-meta > p`), role).toHaveText(use);
  }
});

test('the glyph-form columns put their own Han family first', async ({ page }) => {
  await openTypography(page);
  const firstHan = async (lang: string) => (await families(page, `#glyph-forms [lang="${lang}"]`)).find((family) => HAN_FAMILY.test(family));
  await expect(page.locator('#glyph-forms [lang="ja"]')).toHaveText('直 骨 与');
  expect(await firstHan('ja')).toBe('Noto Sans JP Variable');
  expect(await firstHan('zh-Hans')).toBe('Noto Sans SC Variable');
  expect(await firstHan('zh-Hant')).toBe('Noto Sans TC Variable');
});

test('each script rule sample differs from its sample without the rule', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  await openTypography(page);
  const rule = (id: string, variant: 'with' | 'without', lang: string) => spacing(page, `#rule-${id} [data-variant="${variant}"] [lang="${lang}"]`);

  const trackedThai = await rule('tracking', 'without', 'th');
  expect(trackedThai.letterSpacing).toBeCloseTo(0.12 * trackedThai.fontSize, 2);
  for (const lang of ['th', 'my', 'ko', 'ja']) expect((await rule('tracking', 'with', lang)).letterSpacing, lang).toBe(0);

  for (const [lang, minimum] of [['th', 1.8], ['my', 2], ['ja', 1.6]] as const) {
    const without = await rule('line-height', 'without', lang);
    const withRule = await rule('line-height', 'with', lang);
    expect(without.lineHeight / without.fontSize, `${lang} without the rule`).toBeCloseTo(1.5, 2);
    expect(withRule.lineHeight / withRule.fontSize, `${lang} with the rule`).toBeCloseTo(minimum, 2);
  }

  const sizes = await page.locator('#rule-size .type').evaluateAll((samples) => samples.map((sample) => Number.parseFloat(getComputedStyle(sample).fontSize)));
  expect(sizes, 'Wholly Burmese text gains 2px; the mixed string keeps the body size').toEqual([15, 15, 17, 15]);

  const tabular = await rule('numerals', 'with', 'en');
  expect(tabular.numerals).toBe('tabular-nums');
  expect(tabular.family).toMatch(/^"Geist Mono Variable",/);
  const proportional = await rule('numerals', 'without', 'en');
  expect(proportional.numerals).toBe('proportional-nums');
  expect(proportional.family).toMatch(/^"Geist Variable",/);
});

// The specs cannot read the site's data files, so the built sitemap says which feature and design system pages exist.
const sitemap = readFileSync(fileURLToPath(new URL('../../../var/website/sitemap.xml', import.meta.url)), 'utf8');
const featurePages = [...sitemap.matchAll(/<loc>https:\/\/baander\.app(\/features\/[^<]+)<\/loc>/g)].map((match) => match[1]);
const designSystemPages = [...sitemap.matchAll(/<loc>https:\/\/baander\.app(\/design-system\/[^<]*)<\/loc>/g)].map((match) => match[1]);

for (const path of ['/', '/docs/developer-guide/testing/', '/bac/', '/features/', ...featurePages, ...designSystemPages]) {
  test(`${path}: every character renders from a bundled face and only the slices the text reaches load`, async ({ page }) => {
    await page.goto(path);
    await expect(page.locator('main h1')).toBeVisible();
    const report = await fontCoverage(page, 'body');
    expect(report.missing, 'Each character falls to a declared bundled face that is loaded').toEqual([]);
    expect(report.declaredUnreached, 'The page declares no slice its text does not reach first').toEqual([]);
    expect(report.requestedUnreached, 'The page requests no slice its text does not reach first').toEqual([]);
  });
}

for (const path of designSystemPages) {
  test(`${path}: the renderer draws every character from a bundled Geist or Noto file`, async ({ page }) => {
    await page.goto(path);
    await page.evaluate(async () => {
      for (const details of document.querySelectorAll('details')) details.open = true;
      await new Promise(requestAnimationFrame);
      await document.fonts.ready;
    });
    const used = await renderedFonts(page);
    expect(used.length).toBeGreaterThan(0);
    expect(used.filter(({ familyName, isCustomFont }) => !isCustomFont || !BUNDLED_FAMILY.test(familyName))).toEqual([]);
  });
}

test('the arrows of the marketing pages need no font', async ({ page }) => {
  for (const path of ['/', '/features/', ...featurePages]) {
    const fonts: string[] = [];
    page.on('request', (request) => { if (request.url().endsWith('.woff2')) fonts.push(new URL(request.url()).pathname); });
    await page.goto(path);
    await page.evaluate(() => document.fonts.ready.then(() => undefined));
    expect(fonts.filter((file) => file.includes('noto')), path).toEqual([]);
    page.removeAllListeners('request');
  }
});

test('search results render characters from other pages in bundled faces once results appear', async ({ page }) => {
  const stylesheets: string[] = [];
  page.on('request', (request) => {
    if (/^\/assets\/site\/fonts\/search-[0-9a-f]{16}\.css$/.test(new URL(request.url()).pathname)) stylesheets.push(request.url());
  });
  await page.goto('/docs/');
  expect(await page.locator('body').textContent(), 'The arrow comes only from another page').not.toContain('→');
  await page.evaluate(() => document.fonts.ready.then(() => undefined));
  expect(stylesheets, 'The search stylesheet loads only after a search').toEqual([]);
  await (await openSearch(page)).fill('dependency flow');
  const excerpt = page.locator('#manual-search-results .search-excerpt', { hasText: '→' }).first();
  await expect(excerpt).toBeVisible();
  expect(stylesheets).toHaveLength(1);
  await expect.poll(async () => (await fontCoverage(page, '#manual-search-results')).missing).toEqual([]);
});

test('every character on the typography page renders from a bundled Geist or Noto face', async ({ page }) => {
  await openTypography(page);
  await page.evaluate(async () => {
    for (const section of document.querySelectorAll('.typography-section')) {
      section.scrollIntoView();
      await new Promise(requestAnimationFrame);
    }
    await document.fonts.ready;
  });

  const used = await renderedFonts(page);
  expect(new Set(used.map(({ familyName }) => familyName.replace(/ Thin$/, '')))).toEqual(new Set([
    'Geist', 'Geist Mono', 'Noto Sans Thai', 'Noto Sans Myanmar', 'Noto Sans SC', 'Noto Sans TC', 'Noto Sans JP', 'Noto Sans KR',
  ]));
  expect(used.filter(({ familyName, isCustomFont }) => !isCustomFont || !BUNDLED_FAMILY.test(familyName))).toEqual([]);

  // Each specimen character falls to a declared face in its element's own family order, and that face
  // is loaded at the element's weight and size.
  const missing = await page.evaluate((siteWideLatin) => {
    const ranges = (value: string) => value.split(',').map((part) => {
      const [start, end = start] = part.trim().replace(/^u\+/i, '').split('-');
      return [Number.parseInt(start, 16), Number.parseInt(end, 16)] as const;
    });
    const faces = [...document.fonts].map((face) => ({
      family: face.family.replace(/^"|"$/g, ''),
      ranges: ranges(/^U\+0-10FFFF$/i.test(face.unicodeRange) ? siteWideLatin : face.unicodeRange),
    }));
    const samples = [...document.querySelectorAll('.typography-page .type, .typography-glyphs')];
    return samples.flatMap((element) => {
      const style = getComputedStyle(element);
      const stack = style.fontFamily.split(',').map((family) => family.trim().replace(/^"|"$/g, ''));
      const text = style.textTransform === 'uppercase' ? element.textContent!.toUpperCase() : element.textContent!;
      return [...new Set(text.replace(/\s/g, ''))].flatMap((character) => {
        const code = character.codePointAt(0)!;
        const family = stack.find((name) => faces.some((face) => face.family === name
          && face.ranges.some(([start, end]) => code >= start && code <= end)));
        if (family === undefined) return [`${character} in "${element.textContent}" has no bundled face`];
        return document.fonts.check(`${style.fontStyle} ${style.fontWeight} ${style.fontSize} "${family}"`, character)
          ? []
          : [`${character} in ${family} is not loaded`];
      });
    });
  }, SITE_WIDE_LATIN);
  expect(missing).toEqual([]);
});

for (const width of [1280, 390]) {
  for (const colorScheme of ['light', 'dark'] as const) {
    test(`${width}px ${colorScheme}: the typography page stays within the viewport`, async ({ page }) => {
      await page.setViewportSize({ width, height: 900 });
      await page.emulateMedia({ colorScheme });
      await openTypography(page);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
      const overflowing = await page.locator('.typography-page section, .typography-page section *').evaluateAll((elements) => elements
        .filter((element) => element.scrollWidth > element.clientWidth + 1 && getComputedStyle(element).display !== 'inline')
        .map((element) => element.className || element.tagName));
      expect(overflowing, 'No section or sample scrolls horizontally').toEqual([]);
      const screenshot = test.info().outputPath(`typography-${width}-${colorScheme}.png`);
      await page.screenshot({ path: screenshot, fullPage: true });
      await test.info().attach(`typography-${width}-${colorScheme}`, { path: screenshot, contentType: 'image/png' });
    });
  }
}
