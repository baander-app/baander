import type { Page } from '@playwright/test'
import { test, expect, spaNavigate } from '../fixtures'
import { main } from '../selectors'

const openForm = async (page: Page) => {
  await spaNavigate(page)('/music/playlists')
  await expect(main(page).getByRole('heading', { name: 'Playlists', level: 1 })).toBeVisible()
  await main(page).getByRole('button', { name: 'Create playlist', exact: true }).click()
}

test.describe('Playlists page', () => {
  test('creates a playlist, opens it, and deletes it after a question', async ({ asAdmin: page }) => {
    const name = `Browser check ${Date.now()}`
    await openForm(page)
    await main(page).getByPlaceholder('Playlist name').fill(name)
    await main(page).getByPlaceholder('Description (optional)').fill('Made by a browser test')
    await main(page).getByRole('button', { name: 'Create', exact: true }).click()
    const listed = main(page).getByRole('link', { name })
    await expect(listed).toBeVisible()
    await expect(main(page).getByPlaceholder('Playlist name')).toBeHidden()

    await listed.click()
    await expect(main(page).getByRole('heading', { name, level: 1 })).toBeVisible()

    await page.goBack()
    await main(page).getByRole('button', { name: `Delete ${name}`, exact: true }).click()
    const question = page.getByRole('dialog', { name: 'Delete playlist?' })
    await expect(question).toContainText(name)
    await question.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(listed).toBeVisible()

    await main(page).getByRole('button', { name: `Delete ${name}`, exact: true }).click()
    await question.getByRole('button', { name: 'Delete', exact: true }).click()
    await expect(listed).toHaveCount(0)
  })

  test('creates nothing without a name, and Cancel discards the draft', async ({ asAdmin: page }) => {
    await openForm(page)
    await expect(main(page).getByRole('button', { name: 'Create', exact: true })).toBeDisabled()
    await main(page).getByPlaceholder('Playlist name').fill('A draft')
    await expect(main(page).getByRole('button', { name: 'Create', exact: true })).toBeEnabled()

    await main(page).getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(main(page).getByPlaceholder('Playlist name')).toBeHidden()

    await main(page).getByRole('button', { name: 'Create playlist', exact: true }).click()
    await expect(main(page).getByPlaceholder('Playlist name')).toHaveValue('')
  })

  test('offers rules for a smart playlist', async ({ asAdmin: page }) => {
    await openForm(page)
    await main(page).getByRole('button', { name: 'Smart playlist', exact: true }).click()

    await expect(main(page).getByText('No rules yet. Add a rule to filter songs automatically.')).toBeVisible()
    await main(page).getByRole('button', { name: 'Add rule' }).click()
    await expect(main(page).getByText('No rules yet. Add a rule to filter songs automatically.')).toBeHidden()
  })
})
