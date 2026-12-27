import { expect, type Locator, type Page } from '@playwright/test';

/** Opens the site's search from the header and returns its field, which takes the keyboard focus. */
export async function openSearch(page: Page): Promise<Locator> {
  await page.getByRole('banner').getByRole('button', { name: 'Search', exact: true }).click();
  const field = page.getByRole('searchbox', { name: 'Search Bånder' });
  await expect(field).toBeFocused();
  return field;
}
