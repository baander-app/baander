import { randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test as base, expect, type Browser, type Page } from '@playwright/test';

// A reader who follows a link sees every layout shift between the first paint and the settled page
// as a jump. These checks load pages the way a slow visitor does, so work the scripts and fonts do
// after the first paint cannot hide behind a fast local server, and they allow no shift at all. On a
// slow connection the first paint can also land while the page itself is still arriving, so the
// settled-load check splits every page's HTML and paints it part-way through.

const test = base.extend<{ localRequests: void }>({
  localRequests: [async ({ context, baseURL }, use) => {
    const outbound: string[] = [];
    await context.route('**/*', async (route) => {
      // The Microsoft UET tag is present on every page; callers still must not contact
      // external services, so abort its script without counting it as an outbound request.
      if (new URL(route.request().url()).hostname === 'bat.bing.net') return route.abort();
      if (new URL(route.request().url()).origin !== new URL(baseURL!).origin) {
        outbound.push(route.request().url());
        await route.abort();
      } else {
        await route.continue();
      }
    });
    await use();
    expect(outbound, 'Layout checks must not contact external services').toEqual([]);
  }, { auto: true }],
});

interface RecordedShift {
  value: number;
  time: number;
  sources: string[];
}

// The Layout Instability API entries, which the bundled DOM typings do not declare.
interface LayoutShiftSource {
  node: Node | null;
  previousRect: DOMRectReadOnly;
  currentRect: DOMRectReadOnly;
}

interface LayoutShiftEntry extends PerformanceEntry {
  value: number;
  hadRecentInput: boolean;
  sources: LayoutShiftSource[];
}

declare global {
  interface Window {
    recordedLayoutShifts: RecordedShift[];
  }
}

// The specs cannot read the site's data files, so the built sitemap says which feature and design
// system pages exist.
const site = fileURLToPath(new URL('../../../var/website', import.meta.url));
const sitemap = readFileSync(`${site}/sitemap.xml`, 'utf8');
const featurePages = [...sitemap.matchAll(/<loc>https:\/\/baander\.app(\/features\/[^<]+)<\/loc>/g)].map((match) => match[1]);
const designSystemPages = [...sitemap.matchAll(/<loc>https:\/\/baander\.app(\/design-system\/[^<]*)<\/loc>/g)].map((match) => match[1]);

const pages = ['/', '/docs/operator-guide/', '/bac/', '/features/', ...featurePages, ...designSystemPages];
const viewports = [{ width: 1440, height: 900 }, { width: 390, height: 844 }];
const fontFiles = '**/assets/site/fonts/*.woff2';

async function recordLayoutShifts(page: Page): Promise<void> {
  await page.addInitScript(() => {
    window.recordedLayoutShifts = [];
    const describe = (node: Node | null): string => {
      if (!(node instanceof Element)) return node?.nodeName ?? 'text';
      const classes = [...node.classList].slice(0, 2).join('.');
      return node.tagName.toLowerCase() + (node.id ? `#${node.id}` : '') + (classes ? `.${classes}` : '');
    };
    const rect = (box: DOMRectReadOnly) => `${Math.round(box.x)},${Math.round(box.y)} ${Math.round(box.width)}x${Math.round(box.height)}`;
    new PerformanceObserver((list) => {
      for (const entry of list.getEntries() as LayoutShiftEntry[]) {
        if (entry.hadRecentInput) continue;
        window.recordedLayoutShifts.push({
          value: entry.value,
          time: Math.round(entry.startTime),
          sources: entry.sources.map((source) => `${describe(source.node)} ${rect(source.previousRect)} -> ${rect(source.currentRect)}`),
        });
      }
    }).observe({ type: 'layout-shift', buffered: true });
  });
}

// A slow connection and a slow processor stretch the window between first paint and the moment
// scripts and fonts finish, which is where a shift shows. Holding the font files back further makes
// the page paint in the fallback faces and swap to Geist afterwards, the path a visitor takes when
// the stylesheets are cached but the font files are not.
async function loadSlowly(page: Page, path: string, holdFonts = false): Promise<void> {
  const session = await page.context().newCDPSession(page);
  await session.send('Network.enable');
  await session.send('Network.emulateNetworkConditions', {
    offline: false,
    latency: 150,
    downloadThroughput: (1.5 * 1024 * 1024) / 8,
    uploadThroughput: (750 * 1024) / 8,
  });
  await session.send('Emulation.setCPUThrottlingRate', { rate: 4 });
  if (holdFonts) {
    await page.route(fontFiles, async (route) => {
      await new Promise((resolve) => setTimeout(resolve, 1500));
      await route.continue();
    });
  }
  await page.goto(path, { waitUntil: 'load' });
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(500);
}

// The blocks a paint can show part of, by the names of their start tags in the page source.
const textBlocks = ['p', 'li', 'tr', 'h1', 'h2', 'h3', 'h4', 'dt', 'dd', 'summary', 'figcaption', 'blockquote', 'pre'];

// Where the settled-load check splits a page's HTML, as a byte offset: in the middle of the text of
// the last block the viewport shows after the page's last render-blocking marker, so the first paint
// shows that block cut short and every block above it whole. The browser paints nothing before that
// marker has parsed, so a page whose blocks after it all lie below the viewport is split right after
// the marker. The source is matched to the rendered page by counting the blocks' start tags.
async function splitOffset(browser: Browser, baseURL: string, path: string, viewport: { width: number; height: number }): Promise<number> {
  const context = await browser.newContext({ baseURL, viewport, javaScriptEnabled: false, ignoreHTTPSErrors: true });
  try {
    const page = await context.newPage();
    await page.goto(path);
    await page.evaluate(() => document.fonts.ready);
    const layout = await page.evaluate((selector) => {
      const markers = [...document.querySelectorAll('link[rel="expect"][blocking~="render"]')]
        .map((link) => document.getElementById(link.getAttribute('href')!.slice(1)))
        .filter((element) => element !== null);
      const marker = markers.reduce((last, element) => last.compareDocumentPosition(element) & Node.DOCUMENT_POSITION_FOLLOWING ? element : last);
      const blocks = [...document.querySelectorAll(selector)]
        .filter((element) => marker.compareDocumentPosition(element) & Node.DOCUMENT_POSITION_FOLLOWING);
      const shown = blocks.map((element) => {
        const box = element.getBoundingClientRect();
        return box.height > 0 && box.top < innerHeight && box.bottom > 0;
      });
      return { marker: marker.id, tags: blocks.map((element) => element.localName), last: shown.lastIndexOf(true) };
    }, textBlocks.join(', '));
    // Read as latin1, one character per byte, so string positions are byte offsets.
    const html = readFileSync(`${site}${path}index.html`, 'latin1');
    const markerAt = html.indexOf(`id="${layout.marker}"`);
    const starts = [...html.slice(markerAt).matchAll(new RegExp(`<(${textBlocks.join('|')})(?=[\\s>])`, 'g'))]
      .map((match) => ({ tag: match[1], at: markerAt + match.index }));
    expect(starts.map(({ tag }) => tag), `The source of ${path} must hold the blocks the page renders`).toEqual(layout.tags);
    if (layout.last < 0) {
      return html.indexOf('>', html.indexOf('</', markerAt)) + 1;
    }
    const { tag, at } = starts[layout.last];
    const open = html.indexOf('>', at) + 1;
    const close = html.indexOf(`</${tag}>`, open);
    const spaces: number[] = [];
    let inTag = false;
    for (let index = open; index < close; index++) {
      if (html[index] === '<' || html[index] === '>') inTag = html[index] === '<';
      else if (!inTag && html[index] === ' ') spaces.push(index + 1);
    }
    return spaces.length > 0 ? spaces[Math.floor(spaces.length / 2)] : open;
  } finally {
    await context.close();
  }
}

// The disposable server sends the bytes before the offset at once and holds the rest until the page
// reports its first contentful paint, so the paint always lands while the page is still arriving.
async function splitAtFirstPaint(page: Page, url: string, offset: number): Promise<void> {
  const id = randomUUID();
  await page.route(url, (route) => route.continue({
    headers: { ...route.request().headers(), 'x-baander-split-at': String(offset), 'x-baander-split-id': id },
  }));
  await page.addInitScript((id) => {
    new PerformanceObserver((list, observer) => {
      if (list.getEntriesByName('first-contentful-paint').length === 0) return;
      observer.disconnect();
      fetch(`/__split-release?id=${id}`).catch((error: unknown) => console.error('The rest of the page could not be released', error));
    }).observe({ type: 'paint', buffered: true });
  }, id);
}

async function expectPaintedMidway(page: Page): Promise<void> {
  const { firstPaint, complete } = await page.evaluate(() => ({
    firstPaint: performance.getEntriesByName('first-contentful-paint')[0]?.startTime ?? Infinity,
    complete: (performance.getEntriesByType('navigation')[0] as PerformanceNavigationTiming).responseEnd,
  }));
  expect(firstPaint, 'The first paint must land while the page is still arriving').toBeLessThan(complete);
}

function describeShifts(shifts: RecordedShift[]): string {
  return shifts.map((shift) => `t=${shift.time}ms value=${shift.value.toFixed(4)}: ${shift.sources.join(' | ')}`).join('\n');
}

async function expectNoShift(page: Page): Promise<void> {
  const shifts = await page.evaluate(() => window.recordedLayoutShifts);
  expect(shifts, `Layout shifted after first paint:\n${describeShifts(shifts)}`).toEqual([]);
}

// A fallback face scaled to Geist's advances still differs by a pixel or two on some words, so a
// centred row may slide slightly when Geist replaces it. What it must never do is move a line: a
// changed line count moves everything below it by a whole line, and a header reflow by far more.
async function expectNoLineShift(page: Page): Promise<void> {
  const shifts = await page.evaluate(() => window.recordedLayoutShifts);
  const total = shifts.reduce((sum, shift) => sum + shift.value, 0);
  const moved = shifts.flatMap((shift) => shift.sources).filter((source) => {
    const [, fromX, fromY, toX, toY] = /(-?\d+),(-?\d+) \d+x\d+ -> (-?\d+),(-?\d+)/.exec(source) ?? [];
    return Math.abs(Number(toY) - Number(fromY)) >= 3 || Math.abs(Number(toX) - Number(fromX)) >= 8;
  });
  expect(moved, `A line moved when the fonts arrived:\n${describeShifts(shifts)}`).toEqual([]);
  expect(total, `The font swap shifted more than a few pixels:\n${describeShifts(shifts)}`).toBeLessThan(0.002);
}

for (const viewport of viewports) {
  for (const path of pages) {
    test(`${viewport.width}px ${path}: nothing moves between first paint and settled load`, async ({ page, browser, baseURL }) => {
      await page.setViewportSize(viewport);
      await recordLayoutShifts(page);
      await splitAtFirstPaint(page, new URL(path, baseURL).href, await splitOffset(browser, baseURL!, path, viewport));
      await loadSlowly(page, path);
      await expectNoShift(page);
      await expectPaintedMidway(page);
    });

    test(`${viewport.width}px ${path}: nothing moves when the fonts arrive after first paint`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await recordLayoutShifts(page);
      await loadSlowly(page, path, true);
      const swapped = await page.evaluate(() => [...document.fonts].some((face) => face.family.replaceAll('"', '') === 'Geist Variable' && face.status === 'loaded'));
      expect(swapped, 'Geist must have arrived and replaced the fallback for this check to mean anything').toBe(true);
      await expectNoLineShift(page);
    });
  }
}

// With the Geist files blocked the page paints in the fallback faces for good. Block heights with a
// unitless line-height depend only on the line count, so equal heights prove the fallback wraps the
// text as Geist does; the width of a single-line row proves the glyphs are scaled to Geist's
// advances, which an unadjusted system face misses by several percent. Bold rows cover the faces that
// stand in for Geist's heavier weights, and inline code the mono fallback. The width tolerance covers
// the medium weight, which has no face of its own and renders in the regular one.
const geometryPages = [
  {
    path: '/',
    blocks: '.hero-copy :is(h1, p), .home-section :is(h2, h3, p, li), .site-header nav',
    rows: '.site-header nav, .actions a, .text-action',
  },
  {
    path: '/docs/operator-guide/',
    blocks: '.manual-article :is(h1, h2, h3, p, li), .site-header nav, .manual-breadcrumb',
    rows: '.site-header nav, .manual-breadcrumb, .manual-article code',
  },
  {
    // A long page dense with inline code: the mono face is compared here, line parity on the two pages above.
    path: '/docs/developer-guide/testing/',
    blocks: '.manual-article pre',
    rows: '.manual-article :is(p, li) > code',
  },
  ...['/features/', ...featurePages].map((path) => ({
    path,
    blocks: '.hero-copy :is(h1, p), .home-section :is(h2, h3, p, li), .site-header nav, .feature-breadcrumb, .feature-pager',
    rows: '.site-header nav, .feature-breadcrumb',
  })),
  ...designSystemPages.map((path) => ({
    path,
    blocks: '.manual-article :is(h1, h2, h3, p, li), .site-header nav, .manual-breadcrumb, .chapter-navigation nav',
    rows: '.site-header nav, .manual-breadcrumb',
  })),
];
const rowTolerance = 0.025;

for (const viewport of viewports) {
  for (const { path, blocks: blockSelector, rows: rowSelector } of geometryPages) {
    test(`${viewport.width}px ${path}: text painted in the fallback faces has the lines and widths it has in Geist`, async ({ page }) => {
      // An inline element that wraps has no single width to compare, so only rows that stay on one
      // line in both renderings take part in the width comparison.
      const geometry = () => page.evaluate(async ({ blockSelector, rowSelector }) => {
        await document.fonts.ready;
        return {
          heights: [...document.querySelectorAll(blockSelector)].map((element) => Math.round(element.getBoundingClientRect().height)),
          rows: [...document.querySelectorAll(rowSelector)]
            .map((element) => ({ width: element.getBoundingClientRect().width, lines: element.getClientRects().length })),
        };
      }, { blockSelector, rowSelector });
      await page.setViewportSize(viewport);
      await page.goto(path);
      const withGeist = await geometry();
      const loaded = await page.evaluate(() => [...document.fonts].some((face) => face.family.replaceAll('"', '') === 'Geist Variable' && face.status === 'loaded'));
      expect(loaded, 'Geist must have rendered the reference page').toBe(true);

      await page.route('**/assets/site/fonts/geist*', (route) => route.abort());
      await page.goto(path);
      const withFallback = await geometry();
      const geistStillLoaded = await page.evaluate(() => [...document.fonts].some((face) => face.family.includes('Geist Variable') && face.status === 'loaded'));
      expect(geistStillLoaded, 'The Geist files must be blocked for this comparison').toBe(false);
      expect(withFallback.heights).toEqual(withGeist.heights);
      const compared = withFallback.rows.filter((row, index) => row.lines === 1 && withGeist.rows[index].lines === 1);
      expect(compared.length, 'Some single-line rows must take part in the width comparison').toBeGreaterThan(0);
      withFallback.rows.forEach((row, index) => {
        const reference = withGeist.rows[index];
        if (row.lines !== 1 || reference.lines !== 1) return;
        expect(Math.abs(row.width - reference.width) / reference.width, `row ${index} is ${row.width}px in the fallback and ${reference.width}px in Geist`).toBeLessThan(rowTolerance);
      });
    });
  }
}
