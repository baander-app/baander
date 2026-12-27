import { expect, type Locator, type Page } from '@playwright/test';

export type MenuTitle = 'Features' | 'Get started';

/**
 * Opens a panel of the header and returns it once it is open. Above 640px each title has a panel of
 * its own. At phone width one Menu holds both, so there this opens the menu, unfolds every group
 * under the title and returns the menu.
 */
export async function openMenuPanel(page: Page, title: MenuTitle): Promise<Locator> {
  const navigation = page.getByRole('navigation', { name: 'Main navigation' });
  const phone = navigation.locator('details.menu-phone');
  const onPhone = await phone.isVisible();
  const disclosure = onPhone
    ? phone
    : navigation.locator('details.menu-panel').filter({ has: page.locator(':scope > summary', { hasText: title }) });
  if (await disclosure.getAttribute('open') === null) await disclosure.locator(':scope > summary').click();
  await expect(disclosure).toHaveAttribute('open', '');
  if (onPhone) {
    const folds = phone.locator('.menu-section', { has: page.getByRole('heading', { name: title, exact: true }) }).locator('.menu-fold');
    for (const fold of await folds.all()) if (await fold.getAttribute('open') === null) await fold.locator('summary').click();
  }
  return disclosure;
}
