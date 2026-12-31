// The pictures of the page about books, taken as the second listener, who sees no other library for
// reading: the shelf, an open book, its text larger on warm paper, its bookmarks and highlights, and
// a Japanese book that is set from top to bottom. The preview holds a library of the free books that
// FREE_BOOKS in checks.mjs names, whose texts and covers are in the public domain.
import { answerTo, clearQueue, closeMenu, closeSidePanel, openFromSidebar, requireStored, restPointer, windowPart } from '../application.mjs';
import { SECOND_LISTENER } from '../checks.mjs';

const HOLMES = 'The Adventures of Sherlock Holmes';
const CARBUNCLE = 'The Adventure of the Blue Carbuncle';

// The books that the listener is reading, each with the chapter where they stopped. The last one
// stands first on the shelf.
const BEGUN = [
  { title: 'War and Peace', chapter: 'XV' },
  { title: 'Ved Vejen', chapter: 'III' },
  { title: 'Flatland', chapter: 'VI: Of Recognition by Sight' },
  { title: 'Frankenstein; or, The modern Prometheus', chapter: 'Chapter 11' },
  { title: 'Pride and Prejudice', chapter: 'CHAPTER XX.' },
  { title: HOLMES, chapter: CARBUNCLE },
];

// What is marked in the open story, in the order of its text.
const HIGHLIGHTS = [
  { words: 'a very seedy and disreputable hard-felt hat', color: 'Yellow', note: 'Whose hat is it?' },
  { words: 'A lens and a forceps lying upon the seat of the chair', color: 'Blue' },
];
const BOOKMARKS = [
  { chapter: 'The Redheaded League', note: 'Read this one aloud on Sunday.' },
  { chapter: 'The Adventure of the Speckled Band', note: 'Next.' },
];

const place = page => page.getByRole('slider', { name: 'Place in the book', exact: true });
const panel = page => page.getByRole('complementary', { name: 'Contents, bookmarks and search', exact: true });

/** The controls go away while nobody uses them, and the pictures show them. */
const wakeControls = async ({ page }) => {
  await page.mouse.move(700, 20);
  await page.mouse.move(708, 26);
  await page.waitForTimeout(300);
};

/** The frame of the engine that shows the words, with the box of the words in the window, or null while none does. */
async function findWords(page, words) {
  for (const frame of page.frames().filter(each => each !== page.mainFrame())) {
    const element = await frame.frameElement();
    const edge = await element.boundingBox();
    const ends = await frame.evaluate((sought) => {
      const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
      const range = document.createRange();
      // The lines of a paragraph are divided in the file, and the words can lie in several nodes.
      const letters = [];
      while (walker.nextNode()) {
        const { data } = walker.currentNode;
        for (let at = 0; at < data.length; at += 1) {
          if (data[at] !== '\u00ad' && data[at] !== '\u2060') letters.push({ node: walker.currentNode, at, letter: /\s/.test(data[at]) ? ' ' : data[at] });
        }
      }
      const start = letters.map(({ letter }) => letter).join('').indexOf(sought);
      if (start < 0) return null;
      const box = ({ node, at }) => {
        range.setStart(node, at);
        range.setEnd(node, at + 1);
        const { left, right, top, height } = range.getBoundingClientRect();
        return { left, right, middle: top + height / 2 };
      };
      return { first: box(letters[start]), last: box(letters[start + sought.length - 1]) };
    }, words).catch(() => null);
    if (!ends || !edge) continue;
    const inWindow = ends.first.left + edge.x > 224 && ends.last.right + edge.x < 1136;
    if (inWindow) return { from: { x: edge.x + ends.first.left + 1, y: edge.y + ends.first.middle }, to: { x: edge.x + ends.last.right - 1, y: edge.y + ends.last.middle } };
  }
  return null;
}

async function openBook(page, title) {
  await openFromSidebar(page, 'Books', '/reading/books');
  const shelf = page.locator('main').getByRole('region', { name: 'All titles', exact: true });
  await shelf.getByText(title, { exact: true }).first().click();
  await page.locator('main').getByRole('heading', { level: 1, name: title, exact: true }).waitFor();
}

/** Opens a book at a chapter, from the list on the page of the book. */
async function openChapter(page, title, chapter) {
  await openBook(page, title);
  await page.locator('main').getByRole('button').filter({ has: page.getByText(chapter, { exact: true }) }).first().click();
  await place(page).waitFor();
  await pagesDrawn(page);
}

/** Waits until the engine shows text and the lower bar has its place. */
async function pagesDrawn(page) {
  await page.locator('iframe').first().waitFor();
  await page.waitForFunction(() => /\d\s%/.test(document.querySelector('[role="slider"][aria-label="Place in the book"]')?.getAttribute('aria-valuetext') ?? ''));
  await page.waitForTimeout(800);
}

/** The notices about the marks go by themselves. */
const noticesGone = page => page.waitForFunction(() => document.querySelectorAll('[data-sonner-toast]').length === 0, undefined, { timeout: 20000 });

const coversDrawn = page => page.waitForFunction(() => {
  const covers = [...document.querySelectorAll('main img')];
  return covers.length > 0 && covers.every(cover => cover.complete && cover.naturalWidth > 0);
}, undefined, { timeout: 60000 });

/** Opens the panel at a tab, whichever is open. */
async function openTab(page, name) {
  if (!await panel(page).isVisible()) await page.getByRole('button', { name: 'Contents and bookmarks', exact: true }).click();
  await panel(page).getByRole('tab', { name, exact: true }).click();
  await panel(page).getByRole('tabpanel', { name }).waitFor();
}

async function writeNote(page, note) {
  const dialog = page.getByRole('dialog');
  await dialog.getByRole('textbox').fill(note);
  const stored = answerTo(page, 'PUT', /^\/api\/books\/marks\/[^/]+$/);
  await dialog.getByRole('button', { name: 'Save', exact: true }).click();
  await requireStored(await stored, `the note "${note}"`);
}

/** Marks the words on the pages with the mouse, unless they are marked already. */
async function highlight(page, { words, color, note }) {
  await openTab(page, 'Bookmarks');
  if (await panel(page).getByText(words).first().isVisible()) return;
  const { from, to } = await findWords(page, words) ?? {};
  if (!from) throw new Error(`The page does not show the words "${words}".`);
  await page.mouse.move(from.x, from.y);
  await page.mouse.down();
  await page.mouse.move(from.x + 12, from.y, { steps: 4 });
  await page.mouse.move(to.x, to.y, { steps: 12 });
  await page.mouse.up();
  const stored = answerTo(page, 'POST', /^\/api\/books\/[^/]+\/highlights$/);
  await page.getByRole('toolbar', { name: 'Selected words', exact: true }).getByRole('button', { name: `${color} highlight`, exact: true }).click();
  await requireStored(await stored, `the highlight of "${words}"`);
  if (!note) return;
  const row = panel(page).getByRole('listitem').filter({ hasText: words });
  await row.getByRole('button', { name: /^Actions/ }).click();
  await page.getByRole('menuitem', { name: 'Add a note' }).click();
  await writeNote(page, note);
}

async function bookmark(page, { chapter, note }) {
  await openChapter(page, HOLMES, chapter);
  const button = page.getByRole('button', { name: 'Bookmark this page', exact: true });
  if (!await button.isVisible()) return;
  const stored = answerTo(page, 'PUT', /^\/api\/books\/[^/]+\/bookmarks\/\d+\/\d+$/);
  await button.click();
  await requireStored(await stored, `the bookmark in "${chapter}"`);
  await page.getByRole('button', { name: 'Add a note', exact: true }).first().click();
  await writeNote(page, note);
}

/** Presses choices of the menu View, each by the name of its group and its own, and leaves the menu open. */
async function chooseInView(page, ...choices) {
  await wakeControls({ page });
  if (!await page.getByRole('menu').isVisible()) await page.getByRole('button', { name: 'View', exact: true }).click();
  for (const [group, name] of choices) {
    await page.getByRole('group', { name: group, exact: true }).getByText(name, { exact: true }).click();
  }
}

export default {
  name: 'books',
  account: SECOND_LISTENER,
  preview: 'books',
  steps: [
    {
      title: 'Clear the queue, so that no song takes a part of the window',
      run: async ({ page }) => {
        await clearQueue(page);
        await page.goto('/reading/books');
        await closeSidePanel(page);
      },
    },
    {
      title: 'Begin six books',
      run: async ({ page }) => {
        for (const { title, chapter } of BEGUN) {
          await openChapter(page, title, chapter);
          const stored = answerTo(page, 'PUT', /^\/api\/books\/[^/]+\/position$/);
          await page.getByRole('button', { name: 'Next page', exact: true }).click();
          await requireStored(await stored, `the place in "${title}"`);
        }
      },
    },
    {
      title: 'Open the books',
      run: async ({ page }) => {
        await openFromSidebar(page, 'Books', '/reading/books');
        await page.getByRole('region', { name: 'Continue Reading' }).waitFor();
        await closeSidePanel(page);
        await coversDrawn(page);
        await restPointer(page);
      },
    },
    { picture: 'books-shelf', kind: 'window', film: true, phone: windowPart(224, 0, 456, 600), tablet: windowPart(224, 0, 768, 710) },
    {
      title: 'Set the bookmarks and the highlights of a story',
      run: async ({ page }) => {
        for (const mark of BOOKMARKS) await bookmark(page, mark);
        await openChapter(page, HOLMES, CARBUNCLE);
        for (const mark of HIGHLIGHTS) await highlight(page, mark);
        await noticesGone(page);
      },
    },
    { picture: 'books-marks', kind: 'window', before: wakeControls, phone: windowPart(816, 0, 320, 360), tablet: windowPart(368, 0, 768, 710) },
    {
      title: 'Close the panel and open another story',
      run: async ({ page }) => {
        await panel(page).getByRole('button', { name: 'Close the panel', exact: true }).click();
        // In a window of this width the buttons for turning reach into the text between narrower margins.
        await chooseInView(page, ['Margins', 'Wide']);
        await closeMenu(page);
        // Opened anew, the pages have no ring of the focus, which the key that closed the menu brings.
        await openChapter(page, HOLMES, 'The Redheaded League');
      },
    },
    { picture: 'books-window', kind: 'window', before: wakeControls, phone: windowPart(224, 0, 456, 594), tablet: windowPart(224, 0, 768, 710) },
    {
      title: 'Open the menu of the view with larger text and the warm paper',
      run: async ({ page }) => {
        await openChapter(page, 'Flatland', 'III: Concerning the Inhabitants of Flatland');
        await chooseInView(page, ['Text size', 'Larger'], ['Text size', 'Larger'], ['Text size', 'Larger'], ['Paper', 'Warm']);
        await page.getByText('Text size, 150\u00a0%').waitFor();
        // The menu is higher than the window. Its end has the papers.
        await page.getByRole('menuitemradio', { name: 'Inverted', exact: true }).scrollIntoViewIfNeeded();
        await pagesDrawn(page);
      },
    },
    { picture: 'books-view', kind: 'window', overlay: 'menu', phone: windowPart(680, 110, 456, 600), tablet: windowPart(368, 0, 768, 710) },
    {
      title: 'Take the choices back and open a Japanese book',
      run: async ({ page }) => {
        await chooseInView(page, ['Paper', 'As printed'], ['Margins', 'Normal'], ['Text size', 'Back to 100\u00a0%']);
        await closeMenu(page);
        await openChapter(page, '草枕', '一');
      },
    },
    { picture: 'books-vertical', kind: 'window', before: wakeControls, phone: windowPart(706, 0, 430, 710), tablet: windowPart(378, 0, 758, 710) },
  ],
};
