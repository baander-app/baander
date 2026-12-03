// The pictures of the disc menus page, taken as the listener from a preview whose only library is
// one movie's DVD backups. The steps follow the page's guide: open the movie, open its disc menu,
// skip the intro, move the highlight with the arrow keys and open the scene selection. The disc
// decides what each menu shows, so the scene names the buttons it presses and waits for the
// picture each press brings, and it closes the menu at the end, so no session is left open.
import { awaitedLater, closeSidePanel } from '../application.mjs';
import { LISTENER } from '../checks.mjs';

// The movie the pictures are of: the first disc of a DVD release, named by its image file, since
// no provider is asked for its name.
export const MOVIE = 'HARRY POTTER SORCERERS STONE - Disc 1';

const pathOf = response => new URL(response.url()).pathname;

/**
 * Lists the movie catalog as the Browse page does, by reading the answer the page itself receives
 * when it opens, and counts the Disc menu buttons on the photographed movie's page.
 */
export async function readMovies(page) {
  const listing = awaitedLater(page.waitForResponse(response => pathOf(response) === '/api/movies/' && response.request().method() === 'GET'));
  await page.goto('/movies/browse');
  const answer = await (await listing).json();
  const titles = answer.data.map(movie => movie.title);
  let discVersions = 0;
  if (titles.includes(MOVIE)) {
    await openMovie(page, MOVIE);
    discVersions = await discMenuButton(page).count();
  }
  return { titles, total: answer.meta?.total ?? titles.length, discVersions };
}

const discMenuButton = page => page.locator('main').getByRole('button', { name: 'Disc menu', exact: true });
const menuDialog = page => page.getByRole('dialog').filter({ hasText: 'Disc menu' });

/** Opens the movie's page from the Browse page by its title. */
async function openMovie(page, title) {
  if (!new URL(page.url()).pathname.startsWith('/movies/browse')) await page.goto('/movies/browse');
  await page.locator('main').getByText(title, { exact: true }).first().click();
  await page.getByRole('heading', { name: title, level: 1 }).waitFor();
}

/**
 * Waits until the menu's moving picture is at `seconds`, so that both themes of a picture show the
 * same frame of a looping menu. A menu that does not loop is waited for until it is past that time.
 * The video is only read.
 */
const atFrame = seconds => async ({ page }) => {
  await page.waitForFunction((wanted) => {
    const video = document.querySelector('[role="dialog"] video');
    if (!video || video.readyState < 2) return false;
    return video.loop ? video.currentTime >= wanted && video.currentTime < wanted + 0.4 : video.currentTime >= wanted || video.ended;
  }, seconds, { timeout: 90000, polling: 50 });
};

/** Presses a key in the menu and waits until the highlight the disc draws for it has changed. */
async function press(page, key) {
  const highlight = page.locator('[role="dialog"] img');
  const before = await highlight.getAttribute('src').catch(() => null);
  await page.keyboard.press(key);
  await page.waitForFunction(
    earlier => document.querySelector('[role="dialog"] img')?.getAttribute('src') !== earlier,
    before,
    { timeout: 30000 },
  );
}

/**
 * Waits until the menu shows its menu screen with a highlight: a presentation that loops, or one
 * that has played its transition to the end and holds its last frame. Nothing is still being
 * prepared.
 */
async function menuShown(page) {
  const dialog = menuDialog(page);
  await dialog.getByText('Preparing the disc menu…').waitFor({ state: 'hidden' });
  await page.waitForFunction(() => {
    const video = document.querySelector('[role="dialog"] video');
    return video && (video.loop || video.ended) && video.readyState >= 2 && document.querySelector('[role="dialog"] img') !== null;
  }, null, { timeout: 120000 });
}

export default {
  name: 'disc-menus',
  preview: 'disc',
  account: LISTENER,
  steps: [
    {
      title: 'Open the movie',
      run: async ({ page }) => {
        await openMovie(page, MOVIE);
        await discMenuButton(page).waitFor();
        await closeSidePanel(page);
        await page.locator('main').getByRole('heading', { name: 'Extras', exact: true }).waitFor();
      },
    },
    {
      // The movie's page: Play, Disc menu and the disc's other titles as extras.
      picture: 'disc-menus-movie',
      kind: 'window',
    },
    {
      title: 'Open the disc menu and skip the intro',
      run: async ({ page }) => {
        await discMenuButton(page).click();
        const skip = menuDialog(page).getByRole('button', { name: 'Skip to menu', exact: true });
        await skip.waitFor({ timeout: 120000 });
        await skip.click();
        await skip.waitFor({ state: 'hidden', timeout: 60000 });
        await menuShown(page);
      },
    },
    {
      // The main menu with its first button, Play Movie, highlighted.
      picture: 'disc-menus',
      kind: 'window',
      overlay: 'dialog',
      before: atFrame(6),
    },
    {
      title: 'Open the scene selection',
      run: async ({ page }) => {
        // The third button of the main menu.
        await press(page, 'ArrowDown');
        await press(page, 'ArrowDown');
        await page.keyboard.press('Enter');
        // The menu that was shown still loops until the disc moves on to the transition.
        await page.waitForFunction(() => {
          const video = document.querySelector('[role="dialog"] video');
          return video && !video.loop && !video.ended;
        }, null, { timeout: 30000 });
        await menuShown(page);
        // From the scene selection's first group of chapters, right and down reach its last group.
        await press(page, 'ArrowRight');
        await press(page, 'ArrowDown');
      },
    },
    {
      // The scene selection's first page with the highlight moved to the last group of chapters.
      picture: 'disc-menus-highlight',
      kind: 'window',
      overlay: 'dialog',
      before: atFrame(Infinity),
    },
    {
      title: 'Open the last group of chapters',
      run: async ({ page }) => {
        await press(page, 'Enter');
        await menuShown(page);
      },
    },
    {
      // The chapters 31 to 35, with "main menu" highlighted.
      picture: 'disc-menus-scenes',
      kind: 'window',
      overlay: 'dialog',
      before: atFrame(Infinity),
    },
    {
      title: 'Close the disc menu',
      run: async ({ page }) => {
        await page.keyboard.press('Escape');
        await menuDialog(page).waitFor({ state: 'hidden' });
      },
    },
  ],
};
