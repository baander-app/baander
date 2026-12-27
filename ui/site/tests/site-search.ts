import { expect, type Locator, type Page } from '@playwright/test';

/** Opens the site's search from the header and returns its field, which takes the keyboard focus. */
export async function openSearch(page: Page): Promise<Locator> {
  await page.getByRole('banner').getByRole('button', { name: 'Search', exact: true }).click();
  const field = page.getByRole('searchbox', { name: 'Search Bånder' });
  await expect(field).toBeFocused();
  return field;
}

/**
 * Types the words into the open search and waits for what they find. The results of the words before stay
 * in place until then, so a test that reads them at once would read the old ones.
 */
export async function searchFor(page: Page, words: string): Promise<void> {
  const results = page.locator('#manual-search-results');
  await page.getByRole('searchbox', { name: 'Search Bånder' }).fill(words);
  await expect(results).toHaveAttribute('aria-busy', 'false');
  await expect(page.locator('#manual-search-status')).not.toHaveText(/^(Searching…|Searches the .*)$/);
}
