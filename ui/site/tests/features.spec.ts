import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test as base, expect, type Page } from '@playwright/test';
import { openMenuPanel } from './site-menu';
import { loadedPicture, picturesOn, publishedPictures } from './site-pictures';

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
    expect(outbound, 'Feature pages must load without external services').toEqual([]);
  }, { auto: true }],
});

// The specs cannot read the site's data files, so the built sitemap says which feature pages exist.
const sitemap = readFileSync(fileURLToPath(new URL('../../../var/website/sitemap.xml', import.meta.url)), 'utf8');
const featurePages = [...sitemap.matchAll(/<loc>https:\/\/baander\.app(\/features\/[^<]+)<\/loc>/g)].map((match) => match[1]);
// The page for contributors belongs to no group of the overview; the developer guide leads to it.
const DEVELOPERS = '/features/developers/';
const MIGRATING = '/docs/operator-guide/getting-started/migrating-to-baander/';
const INSTALLATION = '/docs/operator-guide/getting-started/installation/';

/** The feature pages in the order the overview presents them. */
async function overviewLinks(page: Page): Promise<string[]> {
  const response = await page.goto('/features/');
  expect(response?.status()).toBe(200);
  return page.locator('main .feature-group .rows a').evaluateAll((links) => links.map((link) => link.getAttribute('href')!));
}

test('visitors reach the features overview from the header and the footer, and the header marks it on every feature page', async ({ page }) => {
  const overview = async () => (await openMenuPanel(page, 'Features')).getByRole('link', { name: 'All features', exact: true });
  await page.goto('/');
  await expect(await overview()).not.toHaveAttribute('aria-current');
  await expect(page.getByRole('navigation', { name: 'Footer navigation' }).getByRole('link', { name: 'All features', exact: true }))
    .toHaveAttribute('href', '/features/');
  await (await overview()).click();
  await expect(page).toHaveURL(/\/features\/$/);
  await expect(page.locator('main h1')).toBeVisible();
  await expect(await overview()).toHaveAttribute('aria-current', 'page');
  await expect((await openMenuPanel(page, 'Get started')).locator('a[aria-current]')).toHaveCount(0);
  for (const path of featurePages.filter((path) => path !== DEVELOPERS)) {
    await page.goto(path);
    await expect(await overview(), path).toHaveAttribute('aria-current', 'true');
    await expect((await openMenuPanel(page, 'Features')).locator(`a[href="${path}"]`), path).toHaveAttribute('aria-current', 'page');
  }
  // The page for contributors stands under their guide.
  await page.goto(DEVELOPERS);
  await expect((await openMenuPanel(page, 'Features')).locator('a[aria-current]')).toHaveCount(0);
  await expect((await openMenuPanel(page, 'Get started')).getByRole('link', { name: 'Developer guide', exact: true })).toHaveAttribute('aria-current', 'true');
});

test('the overview leads to every feature page the sitemap lists, except the one for developers, which their guide leads to', async ({ page }) => {
  const linked = await overviewLinks(page);
  expect([...linked, DEVELOPERS].sort()).toEqual([...featurePages].sort());
  await page.goto('/docs/developer-guide/');
  await page.locator(`main a[href="${DEVELOPERS}"]`).click();
  await expect(page).toHaveURL(new RegExp(`${DEVELOPERS}$`));
  await expect(page.locator('main h1')).toBeVisible();
});

test('the overview opens on the way to its five groups, and each opens with a picture of its own above its pages', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/features/');
  const jumps = page.getByRole('navigation', { name: 'Groups of features' }).getByRole('link');
  await expect(jumps).toHaveText(['Listening', 'Watching and reading', 'Together', 'On your devices', 'Running it']);
  const pictures = new Set<string>();
  for (const jump of await jumps.all()) {
    const title = await jump.innerText();
    await page.evaluate(() => scrollTo(0, 0));
    await jump.click();
    const group = page.getByRole('region', { name: title, exact: true });
    const heading = group.getByRole('heading', { name: title, exact: true });
    await expect(heading).toBeInViewport({ ratio: 1 });
    await expect(group.locator('.section-intro p'), title).toHaveText(/\S/);
    const picture = group.locator('.app-screenshot').getByRole('img');
    await expect(picture, title).toHaveCount(1);
    await expect(group.locator('figcaption'), title).toBeVisible();
    pictures.add((await loadedPicture(picture)).picture);
    const pages = group.locator('.rows a');
    expect(await pages.count(), title).toBeGreaterThan(0);
    expect((await picture.boundingBox())!.y, title).toBeLessThan((await pages.first().boundingBox())!.y);
    for (const row of await pages.all()) {
      await expect(row.getByRole('heading')).toBeVisible();
      await expect(row.locator('p')).toHaveText(/\S/);
    }
  }
  expect(pictures.size).toBe(await jumps.count());
});

test('what has no page of its own links from its group to a manual page that explains it, at a heading that exists', async ({ page }) => {
  test.slow();
  await page.goto('/features/');
  const entries = await page.locator('.feature-group .feature-more > li').evaluateAll((items) => items.map((item) => ({
    name: item.querySelector('h3')!.firstChild!.textContent!.trim(),
    planned: item.querySelector('h3 .feature-planned')?.textContent ?? null,
    text: item.querySelector('p')!.textContent!,
    links: [...item.querySelectorAll('a')].map((link) => link.getAttribute('href')!),
  })));
  expect(entries.map(({ name }) => name)).toEqual(expect.arrayContaining(['Internet radio', 'Lyrics', 'TV series', 'Offline downloads', 'Moving from another server']));
  // What visitors cannot get yet says so beside its name, and nothing else does.
  expect(entries.filter(({ planned }) => planned !== null).map(({ name, planned }) => [name, planned])).toEqual([['Android app', 'In development']]);
  for (const { name, text, links } of entries) {
    expect(text, name).toMatch(/\S/);
    expect(links, name).toHaveLength(1);
    expect(links[0], name).toMatch(/^\/docs\/(?!operator-guide\/commands\/)/);
    const response = await page.goto(links[0]);
    expect(response?.status(), links[0]).toBe(200);
    const fragment = new URL(links[0], 'https://baander.app').hash.slice(1);
    if (fragment) await expect(page.locator(`[id="${fragment}"]`), links[0]).toHaveCount(1);
  }
});

test('a feature page describes itself under Features, and its breadcrumb shows the trail of its structured data', async ({ page }) => {
  await page.goto('/features/equalizer/');
  await expect(page).toHaveTitle('Equalizer — Features — Bånder');
  const head = await page.evaluate(() => ({
    canonical: document.querySelector('link[rel="canonical"]')?.getAttribute('href'),
    ogUrl: document.querySelector('meta[property="og:url"]')?.getAttribute('content'),
    graph: JSON.parse(document.querySelector('script[type="application/ld+json"]')!.textContent!)['@graph'],
  }));
  expect(head.canonical).toBe('https://baander.app/features/equalizer/');
  expect(head.ogUrl).toBe(head.canonical);
  expect(head.graph.map((node: { '@type': string }) => node['@type'])).toEqual(['WebPage', 'BreadcrumbList']);
  const listed: { name: string; url: string }[] = head.graph[1].itemListElement.map((item: { name: string; item: string }) => ({ name: item.name, url: item.item }));
  expect(listed).toEqual([
    { name: 'Bånder', url: 'https://baander.app/' },
    { name: 'Features', url: 'https://baander.app/features/' },
    { name: 'Equalizer', url: 'https://baander.app/features/equalizer/' },
  ]);
  // The visible trail adds the page's group, a place on the overview, and ends on the page itself.
  const breadcrumb = page.getByRole('navigation', { name: 'Breadcrumb' });
  expect(await breadcrumb.locator('a, [aria-current]').evaluateAll((steps) => steps.map((step) => [step.textContent, step.getAttribute('href')]))).toEqual([
    ['Bånder', '/'], ['Features', '/features/'], ['Listening', '/features/#listening'], ['Equalizer', null],
  ]);
  await expect(breadcrumb.locator('[aria-current="page"]')).toHaveText(listed.at(-1)!.name);
  await breadcrumb.getByRole('link', { name: 'Listening' }).click();
  await expect(page.getByRole('heading', { name: 'Listening', exact: true })).toBeInViewport();

  await expect(breadcrumb.locator('a, [aria-current]')).toHaveText(['Bånder', 'Features']);

  await page.goto(DEVELOPERS);
  await expect(page).toHaveTitle('Find your way around — Developer guide — Bånder');
  await expect(breadcrumb.locator('a, [aria-current]')).toHaveText(['Bånder', 'Developer guide', 'Find your way around']);
});

test('a feature page names its feature above the headline, as the menu calls it, without a label in capitals', async ({ page }) => {
  await page.goto('/');
  const entries = await (await openMenuPanel(page, 'Features')).locator('.menu-groups .menu-entry a')
    .evaluateAll((links) => links.map((link) => [link.getAttribute('href')!, link.textContent!.trim()]));
  expect(entries.length).toBe(featurePages.length - 1);
  for (const [path, name] of entries) {
    await page.goto(path);
    const label = page.locator('.hero-copy > p').first();
    await expect(label, path).toHaveText(name);
    await expect(label, path).toHaveCSS('text-transform', 'none');
    expect((await label.boundingBox())!.y, path).toBeLessThan((await page.locator('main h1').boundingBox())!.y);
  }
});

test.describe('without JavaScript', () => {
  test.use({ javaScriptEnabled: false });
  for (const path of ['/features/', ...featurePages]) {
    test(`${path}: every section, picture and step is readable`, async ({ page }) => {
      await page.goto(path);
      await expect(page.locator('[data-appearance-toggle]')).toBeHidden();
      const headings = await page.locator('main :is(h1, h2, h3)').all();
      expect(headings.length).toBeGreaterThan(0);
      for (const heading of headings) await expect(heading).toBeVisible();
      for (const section of await page.locator('main section[id]').all()) {
        await expect(section.locator('h2')).toBeVisible();
        await expect(section.locator('p').first()).toBeVisible();
      }
      for (const picture of await picturesOn(page)) await loadedPicture(picture);
      for (const caption of await page.locator('main .app-screenshot figcaption').all()) await expect(caption).toHaveText(/\S/);
      if (path === '/features/') return;
      const steps = await page.locator('.feature-steps ol > li').all();
      expect(steps.length).toBeGreaterThan(0);
      for (const step of steps) {
        await expect(step.locator('.step-number')).toBeVisible();
        await expect(step.getByRole('heading')).toBeVisible();
        await expect(step.locator('p')).toBeVisible();
      }
    });
  }
});

for (const viewport of [{ width: 1440, height: 1000 }, { width: 390, height: 844 }]) {
  for (const colorScheme of ['light', 'dark'] as const) {
    test(`${viewport.width}px ${colorScheme}: the overview and every feature page stay within the viewport and show the pictures of the appearance`, async ({ page }) => {
      test.slow();
      await page.setViewportSize(viewport);
      await page.emulateMedia({ colorScheme });
      for (const path of ['/features/', ...featurePages]) {
        const response = await page.goto(path);
        expect(response?.status(), path).toBe(200);
        await expect(page.locator('main h1')).toBeVisible();
        for (const picture of await picturesOn(page)) await loadedPicture(picture);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), path).toBe(true);
      }
    });
  }
}

for (const path of ['/features/', ...featurePages]) {
  test(`${path}: each figure exposes one picture, which follows a theme switch`, async ({ page }) => {
    await page.emulateMedia({ colorScheme: 'dark', reducedMotion: 'reduce' });
    await page.goto(path);
    const pictures = await picturesOn(page);
    const shown = async () => {
      const files: string[] = [];
      for (const picture of pictures) files.push((await loadedPicture(picture)).file);
      return files;
    };
    const dark = await shown();
    await page.getByRole('button', { name: 'Switch to light mode' }).click();
    const light = await shown();
    // The view and the width stay; loadedPicture has checked that the appearance is the new one.
    expect(light.map((file) => file.replace('-light', ''))).toEqual(dark);
    await page.getByRole('button', { name: 'Switch to dark mode' }).click();
    expect(await shown()).toEqual(dark);
  });

  test(`${path}: no picture is shown wider than half its file width, and each reserves its shape before it arrives`, async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto(path);
    for (const picture of await picturesOn(page)) {
      const { file } = await loadedPicture(picture);
      const { shown, candidates } = await picture.evaluate((element: HTMLImageElement) => {
        const { width, height } = element.getBoundingClientRect();
        return {
          shown: { width, height },
          candidates: [...element.closest('picture')!.querySelectorAll<HTMLImageElement | HTMLSourceElement>('source, img')].map((candidate) => ({
            widths: candidate.srcset.split(', ').map((entry) => Number(/ (\d+)w$/.exec(entry)![1])),
            chosen: candidate.srcset.includes(new URL(element.currentSrc).pathname),
            reserved: [Number(candidate.getAttribute('width')), Number(candidate.getAttribute('height'))],
          })),
        };
      });
      for (const { widths, reserved } of candidates) expect(reserved[0], file).toBe(Math.max(...widths) / 2);
      const [width, height] = candidates.find(({ chosen }) => chosen)!.reserved;
      expect(shown.width, file).toBeLessThanOrEqual(width);
      // The picture's border of one pixel on each side lies outside the file's shape.
      expect(Math.abs((shown.height - 2) / (shown.width - 2) - height / width), file).toBeLessThan(0.01);
    }
  });
}

test('the site serves every file a page offers under its recorded hash, as wide as the page says it is', async ({ page }) => {
  test.slow();
  const offered = new Map<string, number>();
  for (const path of ['/', '/features/', ...featurePages]) {
    await page.goto(path);
    const candidates = await page.locator('main .app-screenshot :is(source, img)').evaluateAll((elements) => elements.flatMap((element) =>
      (element.getAttribute('srcset') ?? '').split(', ').map((entry) => entry.trim().split(' '))));
    for (const [address, width] of candidates) offered.set(address, Number(/^(\d+)w$/.exec(width)![1]));
  }
  expect(offered.size).toBeGreaterThan(0);
  expect([...offered.keys()].filter((address) => !publishedPictures.has(address))).toEqual([]);
  // A page loads the files of one appearance and one width, so each file is asked for by itself.
  const served = await page.evaluate((addresses) => Promise.all(addresses.map(async (address) => {
    const response = await fetch(address);
    const type = response.headers.get('content-type');
    const bitmap = await createImageBitmap(await response.blob());
    const { width } = bitmap;
    bitmap.close();
    return { address, status: response.status, type, width };
  })), [...offered.keys()]);
  expect(served).toEqual([...offered].map(([address, width]) => ({ address, status: 200, type: 'image/webp', width })));
});

test('each feature page links to its neighbours in the overview\'s order and to the overview, and the ends do not wrap around', async ({ page }) => {
  const order = await overviewLinks(page);
  for (const path of featurePages) {
    await page.goto(path);
    const pager = page.getByRole('navigation', { name: 'Feature pages' });
    const above = path === DEVELOPERS ? ['Developer guide', '/docs/developer-guide/'] : ['All features', '/features/'];
    await expect(pager.getByRole('link', { name: above[0] }), path).toHaveAttribute('href', above[1]);
    const neighbours = await pager.locator('a[rel]').evaluateAll((links) => links.map((link) => [link.getAttribute('rel'), link.getAttribute('href')]));
    const position = order.indexOf(path);
    expect(neighbours, path).toEqual(position < 0 ? [] : [
      ...(position > 0 ? [['prev', order[position - 1]]] : []),
      ...(position < order.length - 1 ? [['next', order[position + 1]]] : []),
    ]);
  }
});

test('the homepage, the overview and every feature page end with the invitation: what it takes and the way to the installation', async ({ page }) => {
  for (const path of ['/', '/features/', ...featurePages]) {
    await page.goto(path);
    const invitation = page.getByRole('region', { name: 'Run it on your own computer.' });
    await expect(invitation, path).toHaveCount(1);
    await expect(invitation, path).toContainText('free, open source and pre-release');
    // The homepage has said what it takes just above.
    if (path !== '/') await expect(invitation, path).toContainText(/You need Linux, Docker with Compose, .* HTTPS\./);
    await expect(invitation.getByRole('link', { name: 'Install Bånder' }), path).toHaveAttribute('href', `${INSTALLATION}#one-command-install`);
    await expect(invitation.getByRole('link', { name: 'What you need' }), path).toHaveAttribute('href', '/docs/operator-guide/getting-started/system-requirements/');
    const after = await invitation.evaluate((element) => [...element.parentElement!.children].slice([...element.parentElement!.children].indexOf(element) + 1).map((next) => next.getAttribute('aria-label')));
    expect(after, path).toEqual(path.startsWith('/features/') && path !== '/features/' ? ['Feature pages'] : []);
  }
  await page.getByRole('region', { name: 'Run it on your own computer.' }).getByRole('link', { name: 'Install Bånder' }).click();
  await expect(page.locator('#one-command-install')).toBeInViewport();
});

test('the developers page opens on the manual\'s layers diagram, which follows the appearance and fits its column', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 });
  for (const [colorScheme, other] of [['dark', 'light'], ['light', 'dark']] as const) {
    await page.emulateMedia({ colorScheme });
    await page.goto(DEVELOPERS);
    const diagram = page.locator('.hero .feature-manual-block .diagram');
    const shown = diagram.locator(`img.diagram-${colorScheme}`);
    await expect(shown).toBeVisible();
    await expect(diagram.locator(`img.diagram-${other}`)).toBeHidden();
    await expect(shown).toHaveAttribute('alt', /^A bounded context with the full structure has four layers\./);
    await expect(diagram.locator('figcaption')).toHaveText('The four layers of a bounded context and the Shared kernel');
    const frame = await diagram.locator('.diagram-viewport').evaluate((element) => ({ content: element.scrollWidth, box: element.clientWidth }));
    expect(frame.content, `${colorScheme}: the diagram does not scroll sideways`).toBeLessThanOrEqual(frame.box + 1);
    expect((await shown.boundingBox())!.height, `${colorScheme}: the diagram is no taller than a hero picture`).toBeLessThanOrEqual(710);
    // The full-size link and the diagram's source stay on the manual page.
    await expect(diagram.locator('a:visible')).toHaveCount(0);
    await expect(diagram.locator('details')).toBeHidden();
  }
});

test('code borrowed from the manual keeps the manual\'s highlighting and scrolls inside its own box on a phone', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(DEVELOPERS);
  const code = page.locator('#generated-client .feature-manual-block pre');
  await expect(code).toBeVisible();
  const style = await code.evaluate((element) => ({
    plain: getComputedStyle(element).color,
    keyword: getComputedStyle(element.querySelector('.tok-keyword')!).color,
    overflow: getComputedStyle(element).overflowX,
    border: getComputedStyle(element).borderTopStyle,
  }));
  expect(style.keyword).not.toBe(style.plain);
  expect(style.overflow).toBe('auto');
  expect(style.border).toBe('solid');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
});

test('the playlists page names smart playlists only among its limits, and the homepage and the overview not at all', async ({ page }) => {
  await page.goto('/features/playlists/');
  const texts = await page.evaluate(() => {
    const limits = document.querySelector('section[aria-labelledby="good-to-know-title"]')!;
    const rest = document.querySelector('main')!.cloneNode(true) as HTMLElement;
    rest.querySelector('section[aria-labelledby="good-to-know-title"]')!.remove();
    return { limits: limits.textContent!, rest: rest.textContent! };
  });
  expect(texts.limits).toMatch(/Smart playlist/);
  expect(texts.limits).toMatch(/does not evaluate/);
  expect(texts.rest).not.toMatch(/smart|\brules?\b/i);
  for (const path of ['/', '/features/']) {
    await page.goto(path);
    expect(await page.locator('main').textContent(), path).not.toMatch(/smart playlist/i);
  }
});

test('the page about moving playback says that Chromecast and DLNA are not to be had yet and that AirPlay has not met a receiver', async ({ page }) => {
  await page.goto('/features/destinations/');
  const note = page.locator('main .feature-note');
  await expect(note).toHaveCount(1);
  await expect(note).toContainText(/Chromecast and DLNA are in development\..*published images do not offer them/);
  await expect(note).toContainText('Neither has been tried on a receiver yet.');
  await expect(page.getByRole('region', { name: 'Good to know' }).locator('li').filter({ hasText: 'AirPlay' }))
    .toContainText('AirPlay has not been tried on a physical receiver yet');
  const rest = await page.evaluate(() => {
    const main = document.querySelector('main')!.cloneNode(true) as HTMLElement;
    for (const planned of main.querySelectorAll('.feature-note')) planned.remove();
    return main.textContent!;
  });
  expect(rest).not.toMatch(/Chromecast|DLNA|\bcast/i);
  expect(rest).toMatch(/AirPlay…/);
  for (const path of ['/', '/features/']) {
    await page.goto(path);
    expect(await page.locator('main').textContent(), path).not.toMatch(/Chromecast|DLNA/i);
  }
});

test('every feature page says what Bånder is on its first screen and what the steps take before them', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  for (const path of featurePages) {
    await page.goto(path);
    const about = page.locator('.hero-copy').getByText('Bånder is a free media server you run on your own computer.', { exact: true });
    await expect(about, path).toBeInViewport();
    const steps = page.locator('.feature-steps');
    await expect(steps.locator('.section-intro p'), path).toHaveText(/^You need \p{Ll}/u);
    const heading = path === '/features/console/' || path === DEVELOPERS ? /^(?!How it works in the app$)/ : 'How it works in the app';
    await expect(steps.getByRole('heading', { level: 2 }), path).toHaveText(heading);
  }
});

test('the picture of each group on the overview leads to the group\'s first page', async ({ page }) => {
  await page.goto('/features/');
  const targets = await page.locator('.feature-group').evaluateAll((groups) => groups.map((group) => [
    group.querySelector('.app-screenshot a')?.getAttribute('href'), group.querySelector('.rows a')?.getAttribute('href'),
  ]));
  expect(targets.length).toBeGreaterThan(0);
  for (const [picture, first] of targets) expect(picture).toBe(first);
});

test('no picture on a feature page describes itself with an address of a development instance', async ({ page }) => {
  for (const path of ['/features/', ...featurePages]) {
    await page.goto(path);
    const words = await page.locator('main .app-screenshot').evaluateAll((figures) => figures.flatMap((figure) => [
      ...[...figure.querySelectorAll('img')].map((image) => image.alt), figure.querySelector('figcaption')!.textContent!,
    ]));
    for (const text of words) expect(text, path).not.toMatch(/baander\.test/);
  }
});

test('the homepage leads into the feature pages and the groups of the overview from its picture, its reasons and its sections', async ({ page }) => {
  const links = [
    { within: '.hero figcaption', name: 'music library', path: '/features/library/' },
    { within: '.hero .actions', name: 'See all features', path: '/features/' },
    { within: 'section[aria-labelledby="reasons-title"]', name: 'Company, if you want it', path: '/features/parties/' },
    { within: 'section[aria-labelledby="films-title"]', name: 'Your films in Bånder', path: '/features/movies/' },
    { within: 'section[aria-labelledby="films-title"]', name: 'How disc menus work', path: '/features/disc-menus/' },
    { within: 'section[aria-labelledby="destinations-title"]', name: 'How playback moves', path: '/features/destinations/' },
    { within: 'section[aria-labelledby="destinations-title"]', name: 'The desktop and TV app', path: '/features/native-client/' },
    { within: 'section[aria-labelledby="equalizer-title"]', name: 'See the equalizer', path: '/features/equalizer/' },
    { within: 'section[aria-labelledby="invited-title"]', name: 'What you can do together', path: '/features/#together' },
  ];
  for (const { within, name, path } of links) {
    await page.goto('/');
    await page.locator(within).getByRole('link', { name }).click();
    await expect(page, name).toHaveURL(new RegExp(`${path}$`));
    const [, group] = path.split('#');
    await expect(group ? page.locator(`#${group}-title`) : page.locator('main h1'), name).toBeInViewport();
  }
});

test('the homepage gives its reasons without naming another server and links to the migration guides', async ({ page }) => {
  await page.goto('/');
  expect((await page.locator('main').textContent())!).not.toMatch(/\b(?:Plex|Jellyfin|Navidrome|Emby)\b/i);
  const reasons = page.getByRole('region', { name: 'Built to be yours.' });
  expect(await reasons.getByRole('link').evaluateAll((items) => items.map((item) => item.getAttribute('href'))))
    .toEqual(['/features/disc-menus/', '/features/destinations/', '/features/equalizer/', '/features/parties/', 'https://github.com/baander-app/baander']);
  await page.getByRole('region', { name: 'Try it beside the server you have.' }).getByRole('link').click();
  await expect(page).toHaveURL(new RegExp(`${MIGRATING}$`));
  for (const path of [
    '/docs/operator-guide/getting-started/migrating-from-plex/',
    '/docs/operator-guide/getting-started/migrating-from-jellyfin/',
    '/docs/operator-guide/getting-started/migrating-from-navidrome/',
  ]) {
    await page.goto(MIGRATING);
    await page.locator(`main a[href="${path}"]`).first().click();
    await expect(page).toHaveURL(new RegExp(`${path}$`));
    await expect(page.locator('main h1'), path).toBeVisible();
  }
});
