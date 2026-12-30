// The pictures of the page about magazines, taken as the listener: the reader with the overview of
// its pages, the issues of a title, the bookmarks of an issue, a search over all issues and the menu
// of the view. The preview holds a library of magazines besides the sample libraries. Which of them
// are shown stands in var/site-capture/reading.json, which is not a part of the repository:
//
//   {
//     "title": "<the title whose issues are listed>",
//     "issue": { "title": "<title>", "name": "<name of the issue as its card says it>", "page": 24 },
//     "bookmarks": [{ "page": 12, "note": "…" }, { "page": 24 }],
//     "paper": { "page": 30 },
//     "search": "<a word that several issues have>"
//   }
import { readFile } from 'node:fs/promises';
import { join } from 'node:path';
import { answerTo, clearQueue, closeSidePanel, openFromSidebar, requireStored, restPointer, windowPart } from '../application.mjs';
import { LISTENER, NotReady } from '../checks.mjs';
import { SCRATCH } from '../pictures.mjs';

const CHOICE = join(SCRATCH, 'reading.json');
const choice = await readFile(CHOICE, 'utf8').then(JSON.parse, () => null);

const reader = page => page.locator('section[aria-label]').filter({ has: page.getByRole('slider', { name: 'Page', exact: true }) });
const panel = page => page.getByRole('complementary', { name: 'Pages, bookmarks and search', exact: true });
const tab = (page, name) => panel(page).getByRole('tab', { name, exact: true });

/** Waits until every picture in the reader and its panel is there. */
const picturesDrawn = page => page.waitForFunction(() => {
  const images = [...document.querySelectorAll('section[aria-label] img')];
  return images.length > 0 && images.every(image => image.complete && image.naturalWidth > 0);
}, undefined, { timeout: 60000 });

async function openTitle(page, title) {
  await openFromSidebar(page, 'All Titles', '/reading/publications');
  await page.locator('main').getByRole('link', { name: title }).first().click();
  await page.locator('main').getByRole('heading', { level: 1, name: title }).waitFor();
}

async function openIssue(page, { title, name }) {
  await openTitle(page, title);
  await page.locator('main').getByRole('link', { name }).first().click();
  await reader(page).waitFor();
}

async function goToPage(page, number) {
  await page.getByRole('spinbutton', { name: 'Page number' }).or(page.getByRole('textbox', { name: 'Page number' })).fill(String(number));
  await page.keyboard.press('Enter');
  await picturesDrawn(page);
}

/** Opens the panel at a tab, whichever is open. */
async function openTab(page, name) {
  if (!await panel(page).isVisible()) await page.keyboard.press('o');
  await tab(page, name).click();
  await panel(page).getByRole('tabpanel', { name }).waitFor();
}

/** The controls go away while nobody uses them, and the pictures show them. */
const wakeControls = async ({ page }) => {
  await page.mouse.move(420, 300);
  await page.mouse.move(428, 312);
  await page.waitForTimeout(300);
};

export default {
  name: 'reading',
  account: LISTENER,
  preview: 'reading',
  steps: [
    {
      title: 'Clear the queue, so that no song takes a part of the window',
      run: async ({ page }) => {
        if (!choice) throw new NotReady(`${CHOICE} does not name the magazines to show`);
        await clearQueue(page);
        await page.goto('/reading');
        await closeSidePanel(page);
      },
    },
    {
      title: 'Open the issues of a title',
      run: async ({ page }) => {
        await openTitle(page, choice.title);
        await page.locator('main article img').first().waitFor();
        await restPointer(page);
      },
    },
    { picture: 'reading-title', kind: 'window', phone: windowPart(224, 0, 456, 600), tablet: windowPart(224, 0, 768, 710) },
    {
      title: 'Open an issue and set its bookmarks',
      run: async ({ page }) => {
        await openIssue(page, choice.issue);
        for (const { page: number, note } of choice.bookmarks) {
          await goToPage(page, number);
          const button = page.getByRole('button', { name: `Bookmark page ${number}`, exact: true });
          if (!await button.isVisible()) continue;
          const stored = answerTo(page, 'PUT', /^\/api\/reading\/issues\/[^/]+\/bookmarks\/\d+$/);
          await button.click();
          await requireStored(await stored, `the bookmark of page ${number}`);
          if (!note) continue;
          await page.getByRole('button', { name: 'Add a note', exact: true }).first().click();
          const dialog = page.getByRole('dialog');
          await dialog.getByRole('textbox').fill(note);
          const noted = answerTo(page, 'PUT', /^\/api\/reading\/issues\/[^/]+\/bookmarks\/\d+$/);
          await dialog.getByRole('button', { name: 'Save', exact: true }).click();
          await requireStored(await noted, `the note of page ${number}`);
        }
        await goToPage(page, choice.issue.page);
        await openTab(page, 'Pages');
        await picturesDrawn(page);
        // The notices about the bookmarks go by themselves.
        await page.waitForFunction(() => document.querySelectorAll('[data-sonner-toast]').length === 0, undefined, { timeout: 20000 });
      },
    },
    { picture: 'reading-window', kind: 'window', before: wakeControls, phone: windowPart(224, 0, 456, 600), tablet: windowPart(224, 0, 768, 710) },
    { title: 'Show the bookmarks', run: ({ page }) => openTab(page, 'Bookmarks') },
    { picture: 'reading-bookmarks', kind: 'crop', region: ({ page }) => panel(page), margin: 0 },
    {
      title: 'Open the menu of the view with the warm paper',
      run: async ({ page }) => {
        await page.keyboard.press('Escape');
        await goToPage(page, choice.paper.page);
        await page.getByRole('button', { name: 'View', exact: true }).click();
        await page.getByRole('menuitemradio', { name: 'Warm', exact: true }).click();
        await page.getByRole('menu').waitFor();
      },
    },
    { picture: 'reading-paper', kind: 'window', overlay: 'menu', phone: windowPart(680, 0, 456, 560), tablet: windowPart(368, 0, 768, 710) },
    {
      title: 'Take the paper back and search all issues',
      run: async ({ page }) => {
        await page.getByRole('menuitemradio', { name: 'As printed', exact: true }).click();
        await page.keyboard.press('Escape');
        await page.goto('/reading');
        const field = page.locator('main').getByRole('searchbox').or(page.locator('main').getByRole('textbox')).first();
        await field.fill(choice.search);
        await field.press('Enter');
        await page.locator('main mark, main strong').first().waitFor();
        await restPointer(page);
      },
    },
    { picture: 'reading-search', kind: 'window', phone: windowPart(224, 0, 456, 600), tablet: windowPart(224, 0, 768, 710) },
  ],
};
