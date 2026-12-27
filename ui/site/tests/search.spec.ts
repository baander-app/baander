import { expect, test as base, type Locator, type Page } from '@playwright/test';
import { openSearch, searchFor } from './site-search';

const test = base.extend({
  // The site answers from its own files; a request elsewhere is a mistake.
  context: async ({ context, baseURL }, use) => {
    await context.route((url) => url.origin !== new URL(baseURL!).origin, (route) => route.abort());
    await use(context);
  },
});

const installation = '/docs/operator-guide/getting-started/installation/';
const connecting = '/docs/operator-guide/getting-started/connecting-a-phone-or-tv/';
const requirements = '/docs/operator-guide/getting-started/system-requirements/';
const accountRecovery = '/docs/operator-guide/administration/account-recovery/';
const libraryManagement = '/docs/operator-guide/media/library-management/';

/** What people type, the page that answers it, and how far down the list it may stand. */
const questions: [question: string, page: string, within: 1 | 3][] = [
  ['how do I install', `${installation}#one-command-install`, 1],
  ['install bånder', `${installation}#one-command-install`, 1],
  ['installing on my server?', `${installation}#one-command-install`, 1],
  ['change the port', `${installation}#one-command-install`, 1],
  ['how can I change the port of the web server', `${installation}#one-command-install`, 1],
  ['port', connecting, 3],
  ['update', `${installation}#stop-update-and-reset`, 1],
  ['update', '/docs/operator-guide/maintenance/upgrading/', 3],
  ['phone', connecting, 1],
  ['use it on my TV', connecting, 1],
  ['plex', '/docs/operator-guide/getting-started/migrating-from-plex/', 1],
  ['jellyfin', '/docs/operator-guide/getting-started/migrating-from-jellyfin/', 1],
  ['https', `${connecting}#https-through-a-reverse-proxy`, 1],
  ['docker', `${installation}#turnkey-docker-compose`, 1],
  ['requirements', `${requirements}#in-short`, 1],
  ['what do I need', `${requirements}#in-short`, 1],
  ['does it run on windows', `${requirements}#in-short`, 1],
  ['backup', '/docs/operator-guide/maintenance/backup-and-recovery/', 1],
  ['forgot password', `${accountRecovery}#resetting-a-password`, 1],
  ['I forgot my password', `${accountRecovery}#resetting-a-password`, 1],
  ['add music', `${libraryManagement}#creating-libraries`, 1],
  ['music not showing up', '/docs/operator-guide/operations/troubleshooting/#media-not-appearing-after-scan', 1],
  ['folder missing', '/docs/operator-guide/operations/troubleshooting/#a-media-folder-is-refused-or-missing', 1],
  ['tmdb key', '/docs/operator-guide/media/external-apis/#getting-api-keys', 1],
  ['remote access', `${connecting}#which-address-to-use`, 1],
  ['subtitles', '/docs/operator-guide/media/transcoding/#subtitles', 1],
  ['subtitles not working', '/docs/operator-guide/media/transcoding/#subtitles', 1],
  ['lyrics', `${libraryManagement}#lyrics-files`, 1],
  ['uninstall', `${installation}#stop-update-and-reset`, 1],
  ['audio core', '/bac/', 1],
  ['PEAQ', '/bac/', 1],
  ['invited', '/#invited', 1],
  ['android app', `${connecting}#the-android-app`, 1],
  ['gpu', '/docs/operator-guide/media/hardware-acceleration/', 1],
  ['chromecast', '/docs/operator-guide/media/playback-destinations/', 1],
  ['equalizer', '/features/equalizer/', 1],
  ['equaliser', '/features/equalizer/', 1],
  ['watch party', '/features/parties/', 1],
  ['watch together', '/features/parties/', 1],
  ['my link expired', '/#invited', 1],
  ['invite link not working', '/#invited', 1],
  ['invitaion', '/#invited', 1],
  ['subtitels', '/docs/operator-guide/media/transcoding/#subtitles', 1],
  ['reset admin passwrod', `${accountRecovery}#resetting-a-password`, 1],
  ['donwload', `${installation}#one-command-install`, 1],
  ['bakup', '/docs/operator-guide/maintenance/backup-and-recovery/', 1],
  ['jelyfin', '/docs/operator-guide/getting-started/migrating-from-jellyfin/', 3],
  ['playlsit', '/features/playlists/', 1],
  ['internet radio', '/docs/operator-guide/media/internet-radio/', 1],
  ['disc menus', '/features/disc-menus/', 1],
  ['delete a user', '/docs/operator-guide/administration/user-management/#deleting-users', 1],
  ['is it free', '/#reasons-title', 1],
  ['app:library:scan', '/docs/operator-guide/commands/app-library-scan/', 1],
];

const results = (page: Page): Locator => page.locator('#manual-search-results');
const status = (page: Page): Locator => page.locator('#manual-search-status');
const firstLinks = (page: Page): Promise<(string | null)[]> =>
  results(page).locator('> li').evaluateAll((items) => items.map((item) => item.querySelector('a')!.getAttribute('href')));

test('a host\'s questions lead with the page that answers them', async ({ page }) => {
  test.setTimeout(120_000);
  await page.goto('/');
  await openSearch(page);
  for (const [question, address, within] of questions) {
    await searchFor(page, question);
    expect.soft((await firstLinks(page)).slice(0, within), question).toContain(address);
  }
});

test('a word that no page has is named, and the way on is offered', async ({ page }) => {
  await page.goto('/');
  await openSearch(page);
  const help = page.getByRole('dialog').locator('[data-search-help]');
  for (const [query, named] of [['asdfqwer', '“asdfqwer”'], ['zzxqv qwrtzp', '“zzxqv” or “qwrtzp”']]) {
    await searchFor(page, query);
    await expect(status(page)).toHaveText(`No page mentions ${named}. These may help:`);
    await expect(results(page)).toBeHidden();
    await expect(help.getByRole('link')).toHaveText(['What you need', 'Operator manual', 'All features', 'Report a problem']);
  }

  await searchFor(page, 'installing zzxqv');
  await expect(status(page)).toHaveText(/^No page mentions “zzxqv”\. Showing 8 of \d+ pages for “installing”\.$/);
  await expect(help).toBeHidden();

  await searchFor(page, 'equaliser');
  await expect(status(page)).toHaveText(/^No page mentions “equaliser”\. Showing 8 of \d+ pages with a similar word\.$/);
  await expect(results(page).locator('a').first()).toHaveAttribute('href', '/features/equalizer/');

  await searchFor(page, 'chromecast peaq equalizer');
  await expect(status(page)).toHaveText(/^No page has all of these words\. Showing 8 of \d+ pages with some of them\.$/);
});

test('an answer stands before an unknown word\'s missing pages', async ({ page }) => {
  await page.goto('/');
  await openSearch(page);
  await searchFor(page, 'truenas');
  await expect(status(page)).toHaveText('No page mentions “truenas”. This may help:');
  await expect(results(page).locator('a')).toHaveAttribute('href', `${requirements}#in-short`);
});

test('the matching words are marked, and excerpts hold sentences and no code', async ({ page }) => {
  await page.goto('/');
  await openSearch(page);
  await searchFor(page, 'subtitles');
  const marks = await results(page).locator('.search-excerpt mark').allTextContents();
  expect(marks.length).toBeGreaterThan(8);
  for (const mark of marks) expect(mark).toMatch(/subtitle/i);
  await expect(results(page).locator('a mark').first()).toBeVisible();

  await searchFor(page, 'port');
  const excerpts = await results(page).locator('.search-excerpt').allTextContents();
  for (const excerpt of excerpts) {
    expect(excerpt).not.toMatch(/[├└│]/);
    expect(excerpt).not.toContain('curl -fsSL');
  }
});

test('Show more lists the next pages and moves on to the first of them', async ({ page }) => {
  await page.goto('/');
  await openSearch(page);
  await searchFor(page, 'library');
  const items = results(page).locator('> li');
  const before = await items.count();
  const [, total] = /of (\d+) matching pages/.exec((await status(page).textContent())!)!;
  // Pagefind drops a result's text once nothing holds the result, which must not empty the later pages.
  const session = await page.context().newCDPSession(page);
  await session.send('HeapProfiler.collectGarbage');
  await page.getByRole('button', { name: 'Show more' }).click();
  await expect(items).toHaveCount(before + 8);
  await expect(status(page)).toHaveText(`Showing 16 of ${total} matching pages.`);
  await expect(items.nth(before).locator('a').first()).toBeFocused();

  await searchFor(page, 'peaq');
  await expect(page.getByRole('button', { name: 'Show more' })).toBeHidden();
});

test('the search loads only the parts of its index that the words need', async ({ page }) => {
  const chunks: string[] = [];
  page.on('request', (request) => {
    if (request.url().includes('/pagefind/index/')) chunks.push(request.url());
  });
  await page.goto('/');
  await openSearch(page);
  await page.waitForLoadState('networkidle');
  expect(chunks).toEqual([]);
  await searchFor(page, 'equalizer');
  await expect(results(page).locator('> li').first()).toBeVisible();
  expect(chunks).toHaveLength(1);
});

test('every indexed page names a part of the site that the search asks', async ({ page }) => {
  await page.goto('/404.html');
  const { read, strangers } = await page.evaluate(async () => {
    const parts = ['features', 'operator', 'home', 'reference', 'manual', 'commands', 'developer', 'design'];
    const sitemap = await (await fetch('/sitemap.xml')).text();
    const addresses = [...sitemap.matchAll(/<loc>[^<]*?:\/\/[^/<]+([^<]*)<\/loc>/g)].map(([, path]) => path);
    const unnamed: string[] = [];
    for (let start = 0; start < addresses.length; start += 16) {
      await Promise.all(addresses.slice(start, start + 16).map(async (path) => {
        const html = await (await fetch(path)).text();
        const part = /data-pagefind-filter="part:([a-z]+)"/.exec(html)?.[1] ?? '';
        if (html.includes('data-pagefind-body') && !parts.includes(part)) unnamed.push(path);
      }));
    }
    return { read: addresses.length, strangers: unnamed };
  });
  expect(read).toBeGreaterThan(300);
  expect(strangers).toEqual([]);
});

test('a misspelled word is searched for as it was meant, and the search says so', async ({ page }) => {
  await page.goto('/');
  await openSearch(page);
  await searchFor(page, 'subtitels');
  await expect(status(page)).toHaveText(/^No page mentions “subtitels”\. Showing 8 of \d+ pages for “subtitles”\.$/);
});

test('a question without a subject gets a way on instead of silence', async ({ page }) => {
  await page.goto('/');
  const field = await openSearch(page);
  await field.fill('what is bander');
  await expect(status(page)).toHaveText('These may help:');
  await expect(page.locator('[data-search-help]')).toBeVisible();
});

test('Enter opens the first result, also when it is pressed before the results arrive', async ({ page }) => {
  await page.goto('/');
  let field = await openSearch(page);
  await searchFor(page, 'how do I install');
  await field.press('Enter');
  await expect(page).toHaveURL(/\/installation\/#one-command-install$/);
  await expect(page.getByRole('dialog')).toBeHidden();

  await page.goto('/');
  field = await openSearch(page);
  await field.fill('plex');
  await field.press('Enter');
  await expect(page).toHaveURL(/\/migrating-from-plex\/$/);
});

test('Enter pressed before the search script arrives opens the first result once it is there', async ({ page }) => {
  let arrive = (): void => {};
  const held = new Promise<void>((resolve) => { arrive = resolve; });
  await page.route('**/assets/site/search.js*', async (route) => {
    await held;
    await route.continue();
  });
  await page.goto('/');
  const field = await openSearch(page);
  await field.fill('plex');
  await field.press('Enter');
  arrive();
  await expect(page).toHaveURL(/\/migrating-from-plex\/$/);
});

test('the slash and Ctrl+K open the search, but not while somebody types', async ({ page }) => {
  await page.goto('/docs/operator-guide/');
  const field = page.getByRole('searchbox', { name: 'Search Bånder' });
  for (const key of ['/', 'Control+k']) {
    await page.keyboard.press(key);
    await expect(field).toBeFocused();
    await expect(field).toHaveValue('');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toBeHidden();
  }
  await page.keyboard.press('/');
  await expect(field).toBeFocused();
  await page.keyboard.type('a/b');
  await expect(field).toHaveValue('a/b');

  await page.setViewportSize({ width: 1440, height: 900 });
  await expect(page.locator('.header-search .search-key')).toBeVisible();
  await expect(page.locator('.sidebar-search .search-key')).toBeVisible();
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(page.locator('.header-search .search-key')).toBeHidden();
});

test('the results stay in place while the next ones load', async ({ page }) => {
  await page.goto('/');
  const field = await openSearch(page);
  await searchFor(page, 'library');
  const dialog = page.getByRole('dialog');
  const height = (await dialog.boundingBox())!.height;
  // Every change of the dialog's size between two sets of results is recorded.
  await page.evaluate(() => {
    const sizes: number[] = [];
    Object.assign(window, { sizes });
    new ResizeObserver(([entry]) => sizes.push(entry.borderBoxSize[0].blockSize)).observe(document.querySelector('dialog')!);
  });
  await field.press('End');
  await page.keyboard.type(' scan', { delay: 40 });
  await expect(results(page)).toHaveAttribute('aria-busy', 'false');
  await expect(results(page).locator('mark', { hasText: /scan/i }).first()).toBeVisible();
  const sizes = await page.evaluate(() => (window as unknown as { sizes: number[] }).sizes);
  expect(Math.min(...sizes)).toBeGreaterThan(height - 4);
});

test('a manual is searched first, with a switch to the whole site', async ({ page }) => {
  await page.goto('/docs/operator-guide/getting-started/');
  await page.getByRole('button', { name: 'Search manual' }).click();
  const scope = page.getByRole('group', { name: 'Search in' });
  const manual = scope.getByRole('button', { name: 'Operator manual' });
  const site = scope.getByRole('button', { name: 'Whole site' });
  await expect(manual).toHaveAttribute('aria-pressed', 'true');
  await expect(status(page)).toHaveText('Searches the operator manual.');
  // No answer lies in the manual for this one, so the answer from elsewhere leads and the manual's pages follow.
  await searchFor(page, 'equalizer');
  const [answer, ...pages] = await firstLinks(page);
  expect(answer).toBe('/features/equalizer/');
  expect(pages.length).toBeGreaterThan(0);
  for (const address of pages) expect(address).toMatch(/^\/docs\/operator-guide\//);
  await searchFor(page, 'port');
  for (const address of await firstLinks(page)) expect(address).toMatch(/^\/docs\/operator-guide\//);
  await searchFor(page, 'equalizer');
  await site.click();
  await expect(site).toHaveAttribute('aria-pressed', 'true');
  await expect(manual).toHaveAttribute('aria-pressed', 'false');
  await expect(results(page).locator('a').first()).toHaveAttribute('href', '/features/equalizer/');

  await page.goto('/docs/developer-guide/');
  const field = await openSearch(page);
  await searchFor(page, 'plex');
  await expect(status(page)).toHaveText('The developer guide does not mention this.');
  await page.getByRole('button', { name: /^Search the whole site \(\d+ pages\)$/ }).click();
  await expect(results(page).locator('a').first()).toHaveAttribute('href', '/docs/operator-guide/getting-started/migrating-from-plex/');
  await expect(field).toBeFocused();

  await page.goto('/');
  await openSearch(page);
  await expect(page.getByRole('group', { name: 'Search in' })).toHaveCount(0);
  await expect(status(page)).toHaveText('Searches the whole site.');
});

test('Escape clears first and closes second, from the field and from a result', async ({ page }) => {
  await page.goto('/');
  const field = await openSearch(page);
  const dialog = page.getByRole('dialog');
  for (const steps of [0, 2]) {
    await searchFor(page, 'library');
    for (let step = 0; step < steps; step++) await page.keyboard.press('ArrowDown');
    if (steps) await expect(field).not.toBeFocused();
    await page.keyboard.press('Escape');
    await expect(field).toHaveValue('');
    await expect(field).toBeFocused();
    await expect(dialog).toBeVisible();
  }
  // A click on plain text leaves the focus on nothing inside the dialog.
  await searchFor(page, 'library');
  await status(page).click();
  await page.keyboard.press('Escape');
  await expect(field).toHaveValue('');
  await expect(dialog).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(page.getByRole('banner').getByRole('button', { name: 'Search', exact: true })).toBeFocused();
});

test('opening the search again selects the last words', async ({ page }) => {
  await page.goto('/');
  const field = await openSearch(page);
  await searchFor(page, 'equalizer');
  await page.getByRole('dialog').getByRole('button', { name: 'Close' }).click();
  await openSearch(page);
  await page.keyboard.type('port');
  await expect(field).toHaveValue('port');
});

for (const [part, pattern] of [
  ['search script', '**/assets/site/search.js*'], ['index', '**/pagefind/pagefind.js*'], ['answers', '**/search-answers.json'],
] as const) {
  test(`a ${part} that did not load can be tried again`, async ({ page }) => {
    await page.route(pattern, (route) => route.abort());
    await page.goto('/');
    const field = await openSearch(page);
    await field.fill('equalizer');
    await expect(status(page)).toHaveText('Search is unavailable. Check your connection and try again, or start here:');
    await expect(page.getByRole('dialog').getByRole('link', { name: 'Operator manual' })).toBeVisible();
    await page.unroute(pattern);
    await page.getByRole('button', { name: 'Try again' }).click();
    await expect(results(page).locator('a').first()).toHaveAttribute('href', '/features/equalizer/');
    await expect(page.getByRole('button', { name: 'Try again' })).toBeHidden();
    await expect(field).toBeFocused();
  });
}

test('on a phone each result and each section is one large target', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/');
  await openSearch(page);
  await searchFor(page, 'equalizer');
  const hits = results(page).locator('.search-hit');
  for (const hit of await hits.all()) expect((await hit.boundingBox())!.height).toBeGreaterThanOrEqual(44);
  for (const button of await page.getByRole('dialog').getByRole('button').all()) {
    if (await button.isVisible()) expect((await button.boundingBox())!.height).toBeGreaterThanOrEqual(44);
  }
  const section = hits.filter({ has: page.locator('.search-section') }).first();
  const href = await section.locator('a').getAttribute('href');
  // The link covers the excerpt, so the tap goes to a place and not to an element.
  await section.scrollIntoViewIfNeeded();
  const excerpt = (await section.locator('.search-excerpt').boundingBox())!;
  await page.mouse.click(excerpt.x + excerpt.width / 2, excerpt.y + excerpt.height / 2);
  await expect(page).toHaveURL(new RegExp(`${href}$`));
});

test('on a phone held sideways the dialog fills the window and shows whole results', async ({ page }) => {
  await page.setViewportSize({ width: 844, height: 390 });
  await page.goto('/docs/operator-guide/getting-started/');
  await openSearch(page);
  await searchFor(page, 'https');
  const box = (await page.getByRole('dialog').boundingBox())!;
  expect(box.y).toBe(0);
  expect(box.height).toBe(390);
  const second = (await results(page).locator('> li').nth(1).locator('.search-hit').first().boundingBox())!;
  expect(second.y + second.height).toBeLessThanOrEqual(390);
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('ArrowDown');
  await expect(page.locator('dialog a:focus')).toBeInViewport({ ratio: 1 });
});

test('the page that does not exist offers the search first', async ({ page }) => {
  await page.goto('/not-a-public-page/');
  const actions = page.locator('main .actions').locator('a, button');
  await expect(actions.first()).toHaveText('Search the site');
  await actions.first().click();
  await expect(page.getByRole('searchbox', { name: 'Search Bånder' })).toBeFocused();
});
