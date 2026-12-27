// The pictures of the movies page, taken as the listener: the movies' home page with a few films
// begun, the shelf of all films, one film's page and the player. Every film but Big Buck Bunny,
// (c) 2008 Blender Foundation, www.bigbuckbunny.org, CC BY 3.0, is invented.
import { answerTo, clearQueue, closeSidePanel, openMovie, playHere, restPointer, windowPart } from '../application.mjs';
import { LISTENER } from '../checks.mjs';
import { BIG_BUCK_BUNNY } from '../film-manifest.mjs';

// The films "Continue Watching" lists, the one begun last first, and how much of each was seen.
const BEGUN = [
  { title: 'Moonflower Street', seen: 0.62 },
  { title: 'The Orchard Machine', seen: 0.35 },
  { title: 'Last Ferry to Solvik', seen: 0.2 },
  { title: 'Red Kite, Blue Field', seen: 0.8 },
];
// The film whose page is shown, one with a cast.
const OPENED = 'The Orchard Machine';
// The second of the film the player stands at, where the rabbit greets a butterfly.
const SECOND = BIG_BUCK_BUNNY.backdropFrame;

const player = page => page.getByRole('dialog').filter({ has: page.getByRole('slider', { name: 'Seek video', exact: true }) });

/** Moves the film in the player to a place, given as a share of its length, with one press on the timeline. */
async function seekVideo(page, share) {
  const thumb = page.getByRole('slider', { name: 'Seek video', exact: true });
  const { x, y, width, height } = await player(page).locator('[data-slot="slider"]').filter({ has: thumb }).boundingBox();
  await page.mouse.click(x + width * share, y + height / 2);
}

const videoReady = (page, reached) => page.waitForFunction((wanted) => {
  const video = document.querySelector('[role="dialog"] video');
  return video && video.readyState >= 2 && !video.seeking && video.currentTime >= wanted;
}, reached, { timeout: 60000 });

/** Opens a film's page and starts it, from its beginning or from where it was left. */
async function startFilm(page, title) {
  await openMovie(page, title);
  await playHere(page);
  await page.locator('main').getByRole('button', { name: /^(Play|Resume)/ }).first().click();
  await player(page).waitFor({ timeout: 60000 });
  await videoReady(page, 0.1);
}

async function closePlayer(page) {
  await player(page).getByRole('button', { name: 'Back', exact: true }).click();
  await player(page).waitFor({ state: 'hidden' });
}

/** Opens the movies' home page, and waits for its featured film and its rows. */
async function openMovies(page) {
  await page.goto('/movies');
  await page.getByRole('region', { name: 'Featured movie', exact: true }).getByRole('heading', { name: BIG_BUCK_BUNNY.title, exact: true }).waitFor();
  await page.getByRole('heading', { name: 'Continue Watching', exact: true }).waitFor();
}

export default {
  name: 'movies',
  account: LISTENER,
  steps: [
    {
      title: 'Begin a few films, unless they are begun already',
      run: async ({ page }) => {
        const listed = answerTo(page, 'GET', /^\/api\/user\/continue-watching$/);
        await openMovies(page);
        const { data: { items: begun } } = await (await listed).json();
        if (BEGUN.every(({ title }) => begun.some(item => item.title === title))) return;
        for (const { title, seen } of BEGUN.toReversed()) {
          await startFilm(page, title);
          await seekVideo(page, seen);
          await page.waitForTimeout(3000);
          await closePlayer(page);
        }
      },
    },
    {
      title: 'Clear the queue, so that no song takes a part of the window',
      run: async ({ page }) => {
        await openMovies(page);
        await clearQueue(page);
      },
    },
    {
      title: 'Open the movies',
      run: async ({ page }) => {
        await openMovies(page);
        await closeSidePanel(page);
        await restPointer(page);
      },
    },
    {
      // The featured film, the films to go on with and the newest ones.
      picture: 'movies',
      kind: 'window',
      film: true,
      phone: windowPart(240, 16, 456, 560),
      tablet: windowPart(224, 0, 768, 600),
    },
    {
      title: 'Open the shelf of all films',
      run: async ({ page }) => {
        await page.goto('/movies/browse');
        await closeSidePanel(page);
        await page.locator('main article img').nth(9).waitFor();
        await restPointer(page);
      },
    },
    {
      picture: 'movies-browse',
      kind: 'window',
      film: true,
      phone: windowPart(224, 0, 456, 600),
      tablet: windowPart(224, 0, 768, 710),
    },
    {
      title: 'Open a film',
      run: async ({ page }) => {
        await openMovie(page, OPENED);
        await closeSidePanel(page);
        await page.locator('main img').first().waitFor();
        await restPointer(page);
      },
    },
    {
      picture: 'movies-details',
      kind: 'window',
      film: true,
      phone: windowPart(448, 8, 416, 312),
      tablet: windowPart(224, 0, 768, 710),
    },
    {
      title: 'Play Big Buck Bunny up to the butterfly',
      run: async ({ page }) => {
        await startFilm(page, BIG_BUCK_BUNNY.title);
        await player(page).getByRole('button', { name: 'Pause', exact: true }).click();
        const length = await page.evaluate(() => document.querySelector('[role="dialog"] video').duration);
        // The film goes on where an earlier run left it, which is this second, and a press on the
        // timeline's own handle moves nothing, so the film goes past it first.
        await seekVideo(page, 0.5);
        await videoReady(page, length * 0.45);
        await seekVideo(page, SECOND / length);
        await page.waitForFunction(wanted => Math.abs(document.querySelector('[role="dialog"] video').currentTime - wanted) < 0.6, SECOND);
        await videoReady(page, 0);
      },
    },
    {
      picture: 'movies-player',
      kind: 'window',
      film: true,
      overlay: 'dialog',
      // The controls hide a moment after the pointer rests.
      before: async ({ page }) => {
        await page.mouse.move(560, 300);
        await page.mouse.move(568, 320);
        await page.waitForTimeout(300);
      },
      phone: windowPart(280, 120, 416, 590),
      tablet: windowPart(184, 170, 768, 540),
    },
    {
      title: 'Close the player',
      run: ({ page }) => closePlayer(page),
    },
  ],
};
