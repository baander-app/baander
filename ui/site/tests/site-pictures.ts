import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { expect, type Locator, type Page } from '@playwright/test';

/** One published file of a picture of the application, as the capture record lists it. */
export interface PictureFile {
  picture: string;
  /** The file's name in the record, such as `library-light-half.webp`. */
  file: string;
  appearance: 'dark' | 'light';
}

const captures: Record<string, { files: Record<string, string> }> = JSON.parse(
  readFileSync(fileURLToPath(new URL('../features/captures.json', import.meta.url)), 'utf8'),
);

/** Every recorded file by the address the site serves it at, which carries the start of its hash. */
export const publishedPictures = new Map<string, PictureFile>(Object.entries(captures).flatMap(([picture, { files }]) =>
  Object.entries(files).map(([file, hash]): [string, PictureFile] => [
    `/assets/site/screenshots/${file.replace(/\.webp$/, '')}-${hash.slice(0, 16)}.webp`,
    { picture, file, appearance: file.includes('-light', picture.length) ? 'light' : 'dark' },
  ])));

/** Whether a view of a picture was captured in the light appearance too; a television has the dark one alone. */
export const hasLightFile = (picture: string) => captures[picture].files[`${picture}-light.webp`] !== undefined;
/** Whether a picture has a crop for phones, which takes the place of the whole view there. */
export const hasPhoneCrop = (picture: string) => captures[picture].files[`${picture}-phone.webp`] !== undefined;

/**
 * Scrolls to a picture, waits until the file of the page's appearance is on show and returns that
 * file. The appearance is the one the visitor chose, or without scripts the system's.
 */
export async function loadedPicture(image: Locator): Promise<PictureFile> {
  await image.scrollIntoViewIfNeeded();
  await expect(image).toBeVisible();
  const { picture } = publishedPictures.get((await image.getAttribute('src'))!)!;
  const light = await image.evaluate(() => document.documentElement.dataset.theme
    ? document.documentElement.dataset.theme === 'balanced'
    : matchMedia('(prefers-color-scheme: light)').matches);
  const shown = async () => {
    const { path, loaded } = await image.evaluate((element: HTMLImageElement) => ({
      path: element.currentSrc && new URL(element.currentSrc).pathname, loaded: element.complete && element.naturalWidth > 0,
    }));
    return { loaded, file: publishedPictures.get(path) };
  };
  await expect.poll(async () => {
    const { loaded, file } = await shown();
    return { loaded, picture: file?.picture, appearance: file?.appearance };
  }).toEqual({ loaded: true, picture, appearance: light && hasLightFile(picture) ? 'light' : 'dark' });
  await expect(image).toHaveCSS('filter', 'none');
  return (await shown()).file!;
}

/** The pictures on the page, each as the one image a reader or a screen reader finds in its figure. */
export async function picturesOn(page: Page): Promise<Locator[]> {
  const figures = await page.locator('main .app-screenshot').all();
  const images = figures.map((figure) => figure.getByRole('img'));
  for (const image of images) await expect(image).toHaveCount(1);
  return images;
}

/** Collects the picture files the page asks the server for, from now on. */
export function requestedPictures(page: Page): PictureFile[] {
  const requested: PictureFile[] = [];
  page.on('request', (request) => {
    const file = publishedPictures.get(new URL(request.url()).pathname);
    if (file) requested.push(file);
  });
  return requested;
}
