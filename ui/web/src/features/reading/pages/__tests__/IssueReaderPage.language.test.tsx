import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { expect, it } from 'vitest'
import { ISSUE, ISSUE_PATH, readerHarness } from '../../__tests__/reader-harness'

const reader = readerHarness()

it.each([
  ['da', 'da'],
  [null, ''],
])('marks the words of an issue whose language is %s with lang="%s"', async (language, lang) => {
  reader.api.onGet(`${ISSUE_PATH}/search`).reply(200, {
    data: { total: 1, pages: [{ page: 9, line: [{ text: 'the ', match: false }, { text: 'harbour', match: true }] }] },
  })
  await reader.openIssue({ publication: { ...ISSUE.publication, language } }, '?page=4&q=harbour')

  expect((await screen.findByText('Words of page 4')).closest('[lang]')).toHaveAttribute('lang', lang)

  await userEvent.click(screen.getByRole('button', { name: 'Search this issue' }))
  expect((await screen.findByText('harbour', { selector: 'mark' })).closest('[lang]')).toHaveAttribute('lang', lang)

  await userEvent.click(screen.getByRole('button', { name: 'View' }))
  await userEvent.click(screen.getByRole('switch', { name: 'Read as text' }))
  await waitFor(() => expect(document.querySelector('[data-page-text] article')).toHaveAttribute('lang', lang))
})
