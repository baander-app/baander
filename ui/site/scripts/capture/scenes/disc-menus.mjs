// The pictures of the disc menus page, taken as the listener from a preview whose only library is
// one movie's DVD backups. The steps follow the page's guide: open the movie, open its disc menu,
// skip the intro, move the highlight with the arrow keys and press a button. The disc decides what
// each menu shows, so the scene names the buttons it presses and waits for the picture each press
// brings, and it closes the menu at the end, so no session is left open.
import { WINDOW, openMovie, readFilms } from '../application.mjs';
import { LISTENER } from '../checks.mjs';

// The movie the pictures are of: the first disc of a DVD release. The scan names a disc after its
// image file, so its title, its year and its poster are set in the preview before the capture.
export const MOVIE = "Harry Potter and the Sorcerer's Stone";

// The menu keeps its shape between a title bar and a margin, and in the usual window that leaves
// black at its sides. In a window this much taller it is exactly as wide as the window.
const MENU_WINDOW = { ...WINDOW, height: WINDOW.height + 12 };

/** Lists the movies, and counts the Disc menu buttons on the photographed movie's page. */
export async function readMovies(page) {
  const movies = await readFilms(page);
  if (!movies.titles.includes(MOVIE)) return { ...movies, discVersions: 0 };
  await openMovie(page, MOVIE);
  return { ...movies, discVersions: await discMenuButton(page).count() };
}

const main = page => page.locator('main');
const discMenuButton = page => main(page).getByRole('button', { name: 'Disc menu', exact: true });
const menuDialog = page => page.getByRole('dialog').filter({ hasText: 'Disc menu' });
const menuPicture = page => menuDialog(page).locator('video');

/** The rectangle of the menu from one share of its width to another, in whole pixels of the window. */
async function menuPart(page, from, to) {
  const { x, y, width, height } = await menuPicture(page).boundingBox();
  const left = Math.ceil(x + width * from);
  const top = Math.ceil(y);
  return { x: left, y: top, width: Math.floor(x + width * to) - left, height: Math.floor(y + height) - top };
}

/**
 * A step's region that is a part of the menu. It answers the two questions a crop asks of an
 * element: its rectangle, and whether something covers it, which is asked of the whole menu.
 */
const partOfMenu = (from, to) => ({ page }) => [{
  boundingBox: () => menuPart(page, from, to),
  evaluate: (question, input) => menuPicture(page).evaluate(question, input),
}];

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

/** Presses keys in the menu, and after each waits until the highlight the disc draws has changed. */
async function press(page, ...keys) {
  const highlight = page.locator('[role="dialog"] img');
  for (const key of keys) {
    const before = await highlight.getAttribute('src').catch(() => null);
    await page.keyboard.press(key);
    await page.waitForFunction(
      earlier => document.querySelector('[role="dialog"] img')?.getAttribute('src') !== earlier,
      before,
      { timeout: 30000 },
    );
  }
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

/** Presses the highlighted button of a looping menu and waits for the menu it opens. */
async function openMenu(page) {
  await page.keyboard.press('Enter');
  // The menu that was shown still loops until the disc moves on to the transition.
  await page.waitForFunction(() => {
    const video = document.querySelector('[role="dialog"] video');
    return video && !video.loop && !video.ended;
  }, null, { timeout: 30000 });
  await menuShown(page);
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
        // The panel beside the page stays open: beside it the title wraps, and the crop is narrow
        // enough for a phone to show its text readably.
        await page.getByRole('button', { name: 'Close context panel', exact: true }).waitFor();
        await main(page).getByRole('img', { name: MOVIE, exact: true }).waitFor();
      },
    },
    {
      // The top of the movie's page: the poster, the title, Play and Disc menu.
      picture: 'disc-menus-movie',
      kind: 'crop',
      region: ({ page }) => [
        main(page).getByRole('img', { name: MOVIE, exact: true }),
        main(page).getByRole('button', { name: 'Play', exact: true }).first(),
        discMenuButton(page),
      ],
      margin: 24,
    },
    {
      title: 'Open the disc menu and skip the intro',
      run: async ({ page }) => {
        await page.setViewportSize(MENU_WINDOW);
        await discMenuButton(page).click();
        const skip = menuDialog(page).getByRole('button', { name: 'Skip to menu', exact: true });
        await skip.waitFor({ timeout: 120000 });
        await skip.click();
        await skip.waitFor({ state: 'hidden', timeout: 60000 });
        await menuShown(page);
      },
    },
    {
      // The main menu with its first button, Play Movie, highlighted. A phone gets the buttons, the
      // film's title and the castle's tower.
      picture: 'disc-menus',
      kind: 'crop',
      film: true,
      overlay: 'dialog',
      before: atFrame(6),
      region: partOfMenu(0, 1),
      phone: ({ page }) => menuPart(page, 0.17, 0.62),
    },
    {
      title: 'Open the special features',
      run: async ({ page }) => {
        await press(page, 'ArrowDown');
        await openMenu(page);
        // From "Cast & Crew", the first entry.
        await press(page, 'ArrowDown', 'ArrowDown');
      },
    },
    {
      // The special features with the highlight moved to "Theatrical Trailer". The part to the left
      // is a closed door.
      picture: 'disc-menus-highlight',
      kind: 'crop',
      film: true,
      overlay: 'dialog',
      before: atFrame(Infinity),
      region: partOfMenu(0.26, 1),
    },
    {
      title: 'Return to the main menu and open the scene selection',
      run: async ({ page }) => {
        await press(page, 'ArrowDown');
        await page.keyboard.press('Enter');
        await page.waitForFunction(() => document.querySelector('[role="dialog"] video')?.loop, null, { timeout: 60000 });
        await menuShown(page);
        await press(page, 'ArrowDown', 'ArrowDown');
        await openMenu(page);
        await press(page, 'ArrowRight', 'ArrowUp');
      },
    },
    {
      // The scene selection's first six chapters with the highlight on the next group, 7 to 12. The
      // part to the right is a closed door.
      picture: 'disc-menus-scenes',
      kind: 'crop',
      film: true,
      overlay: 'dialog',
      before: atFrame(Infinity),
      region: partOfMenu(0.09, 0.84),
    },
    {
      title: 'Close the disc menu',
      run: async ({ page }) => {
        await page.keyboard.press('Escape');
        await menuDialog(page).waitFor({ state: 'hidden' });
        await page.setViewportSize(WINDOW);
      },
    },
  ],
};
