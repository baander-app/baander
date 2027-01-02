import { act, fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useLastSearchesStore } from '@/features/reader/stores/last-searches-store'
import { aBookmark, known } from '../../__tests__/fixtures'
import { announced, COMIC, ISSUE, NARROW, press, readerHarness } from '../../__tests__/reader-harness'
import { useReaderViewStore } from '../../stores/reader-view-store'

const reader = readerHarness()
const { openIssue } = reader

const button = (name: string | RegExp) => screen.getByRole('button', { name })
const panel = () => within(screen.getByRole('complementary', { name: 'Pages, bookmarks and search' }))
const sign = (page: number) => document.querySelector(`[data-sign="${page}"]`)
const HUNDRED_PAGES = {
  pageCount: 100,
  pageSizes: Array.from({ length: 100 }, (): [number, number] => [600, 800]),
}

describe('a bookmark', () => {
  it('is set and removed with B or the button, and shows on the page and in its announced name', async () => {
    await openIssue({ reading: { page: 4, readAt: null, updatedAt: null } })
    press('b')
    expect(await screen.findByRole('button', { name: 'Add a note' })).toBeVisible()
    expect(sign(4)).not.toBeNull()
    expect(announced()).toHaveTextContent('Pages 4 and 5 of 12, page 4 bookmarked')
    expect(reader.marks).toMatchObject([{ page: 4, note: null }])

    await userEvent.click(button('Remove the bookmark of page 4'))
    await waitFor(() => expect(reader.marks).toEqual([]))
    expect(screen.queryByRole('button', { name: 'Add a note' })).toBeNull()
    expect(sign(4)).toBeNull()
    expect(announced()).toHaveTextContent('Pages 4 and 5 of 12')
    expect(button('Bookmark page 4')).toBeEnabled()
  })

  it('concerns the first page of a pair, and leaves the other one alone', async () => {
    reader.marks = [aBookmark(5)]
    await openIssue({ reading: { page: 4, readAt: null, updatedAt: null } })
    await waitFor(() => expect(sign(5)).not.toBeNull())
    expect(screen.getByRole('textbox', { name: 'Page number' })).toHaveValue('4–5')

    press('b')
    await waitFor(() => expect(reader.marks.map(({ page }) => page)).toEqual([4, 5]))
    expect(announced()).toHaveTextContent('Pages 4 and 5 of 12, bookmarked')
  })

  it('shows at once, and goes back with the reason when the server refuses it', async () => {
    const reason = 'This issue has as many bookmarks as it can hold. Remove one to add another.'
    let answer = () => {}
    reader.gate = new Promise(resolve => { answer = resolve })
    reader.refusal = { status: 409, message: reason }
    await openIssue()
    press('b')
    await waitFor(() => expect(sign(1)).not.toBeNull())

    answer()
    expect(await screen.findByText(reason)).toBeVisible()
    expect(sign(1)).toBeNull()
  })

  it('says to try again when the server cannot tell why', async () => {
    reader.refusal = { status: 500, message: 'Internal error' }
    await openIssue()
    press('b')
    expect(await screen.findByText('Page 1 could not be bookmarked. Try again.')).toBeVisible()
  })

  it('ends as the last of several quick presses left it', async () => {
    await openIssue()
    press('b')
    await waitFor(() => expect(sign(1)).not.toBeNull())
    press('b')
    await waitFor(() => expect(sign(1)).toBeNull())
    press('b')
    await waitFor(() => expect(sign(1)).not.toBeNull())
    await waitFor(() => expect(reader.api.history.put.length + reader.api.history.delete.length).toBe(3))
    expect(reader.marks).toHaveLength(1)
  })

  it('can be set at the corner of each page of a pair, which goes away with the bars', async () => {
    await openIssue({ reading: { page: 4, readAt: null, updatedAt: null } })
    const ribbons = () => [...document.querySelectorAll<HTMLElement>('[data-ribbon]')]
    expect(ribbons().map(({ ariaLabel }) => ariaLabel)).toEqual(['Bookmark page 4', 'Bookmark page 5'])
    // The button in the bar is enough for keys and a screen reader.
    expect(screen.getAllByRole('button', { name: 'Bookmark page 4' })).toHaveLength(1)
    await userEvent.click(button('Bookmark page 5'))
    await waitFor(() => expect(reader.marks).toMatchObject([{ page: 5, note: null }]))
    expect(sign(5)).not.toBeNull()
    expect(button('Remove the bookmark of page 5')).toHaveAttribute('aria-pressed', 'true')
    expect(button('Bookmark page 4')).toBeEnabled()

    await userEvent.click(ribbons()[0])
    await waitFor(() => expect(reader.marks).toHaveLength(2))
    press('ArrowLeft')
    press('Home')
    await waitFor(() => expect(announced()).toHaveTextContent('Page 1 of 12'))
    expect(ribbons()).toEqual([])
  })

  it('offers its note behind the button that set it, until the page is turned', async () => {
    await openIssue({ reading: { page: 4, readAt: null, updatedAt: null } })
    button('Bookmark page 4').focus()
    await userEvent.keyboard('{Enter}')
    const offer = await screen.findByRole('button', { name: 'Add a note' })
    await userEvent.tab()
    expect(offer).toHaveFocus()
    press('ArrowRight')
    expect(screen.queryByRole('button', { name: 'Add a note' })).toBeNull()
    press('ArrowLeft')
    expect(announced()).toHaveTextContent('Pages 4 and 5 of 12')
    expect(screen.queryByRole('button', { name: 'Add a note' })).toBeNull()
  })

  it('takes a note at its ribbon, and comes back with it after a removal', async () => {
    await openIssue()
    press('b')
    await userEvent.click(await screen.findByRole('button', { name: 'Add a note' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'Page 1' }))
    expect(dialog.getByRole('textbox', { name: 'Note' })).toHaveFocus()
    // The keys belong to the note: `b` and `o` are letters here.
    await userEvent.keyboard('book for the boat')
    await userEvent.click(dialog.getByRole('button', { name: 'Save' }))
    expect(await screen.findByText('The note was saved')).toBeVisible()
    expect(reader.marks).toMatchObject([{ page: 1, note: 'book for the boat' }])
    expect(screen.queryByRole('dialog')).toBeNull()

    press('b')
    expect(await screen.findByText('The bookmark of page 1 was removed')).toBeVisible()
    await userEvent.click(button('Undo'))
    await waitFor(() => expect(reader.marks).toMatchObject([{ page: 1, note: 'book for the boat' }]))
    expect(sign(1)).not.toBeNull()
  })

  it('can be copied with all the others, in the order of the pages', async () => {
    const writeText = vi.fn<(text: string) => Promise<void>>(() => Promise.resolve())
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
    reader.marks = [aBookmark(4, 'The harbour library'), aBookmark(9)]
    await openIssue()
    press('o')
    await userEvent.click(panel().getByRole('tab', { name: 'Bookmarks' }))
    fireEvent.click(await panel().findByRole('button', { name: 'Copy all' }))
    expect(await screen.findByText('Copied')).toBeVisible()
    expect(writeText.mock.calls[0][0]).toMatch(/^\S.*\n\nPage 4, bookmark\nNote: The harbour library\n\nPage 9, bookmark$/)
  })
})

describe('the note of a bookmark', () => {
  async function writeNote(name: 'Add a note' | 'Edit the note') {
    press('o')
    await userEvent.click(panel().getByRole('tab', { name: 'Bookmarks' }))
    await userEvent.click(await panel().findByRole('button', { name: 'Actions for the bookmark of page 4' }))
    await userEvent.click(screen.getByRole('menuitem', { name }))

    return within(await screen.findByRole('dialog', { name: 'Page 4' }))
  }

  beforeEach(() => { reader.marks = [aBookmark(4, 'The harbour library')] })

  it('is changed from the list, and removed when it is emptied', async () => {
    await openIssue()
    const dialog = await writeNote('Edit the note')
    expect(dialog.getByRole('textbox')).toHaveValue('The harbour library')
    await userEvent.clear(dialog.getByRole('textbox'))
    await userEvent.click(dialog.getByRole('button', { name: 'Save' }))

    expect(await screen.findByText('The note was removed')).toBeVisible()
    expect(reader.marks).toMatchObject([{ page: 4, note: null }])
  })

  it('stays as it was after Cancel and after Escape, which keep the typed words for the next time', async () => {
    await openIssue()
    const dialog = await writeNote('Edit the note')
    expect(dialog.queryByText('These words are not saved yet.')).toBeNull()
    await userEvent.type(dialog.getByRole('textbox'), ' of Ghita Nørby')
    await userEvent.click(dialog.getByRole('button', { name: 'Cancel' }))
    expect(screen.queryByRole('dialog')).toBeNull()

    const openAgain = async () => {
      await userEvent.click(panel().getByRole('button', { name: 'Actions for the bookmark of page 4' }))
      await userEvent.click(screen.getByRole('menuitem', { name: 'Edit the note' }))

      return within(await screen.findByRole('dialog', { name: 'Page 4' }))
    }
    const again = await openAgain()
    expect(again.getByRole('textbox')).toHaveValue('The harbour library of Ghita Nørby')
    expect(again.getByRole('textbox')).toHaveAccessibleDescription('These words are not saved yet.')
    await userEvent.type(again.getByRole('textbox'), ', twice{Escape}')
    expect(screen.queryByRole('dialog')).toBeNull()
    // Escape closes nothing else.
    expect(panel().getByText('The harbour library')).toBeVisible()
    expect(reader.api.history.put).toEqual([])

    const last = await openAgain()
    expect(last.getByRole('textbox')).toHaveValue('The harbour library of Ghita Nørby, twice')
    await userEvent.click(last.getByRole('button', { name: 'Discard them' }))
    expect(last.getByRole('textbox')).toHaveValue('The harbour library')
    expect(last.getByRole('textbox')).toHaveFocus()
    expect(last.queryByText('These words are not saved yet.')).toBeNull()
    await userEvent.keyboard('{Escape}')
    expect((await openAgain()).getByRole('textbox')).toHaveValue('The harbour library')
  })

  it('is saved with Ctrl+Enter, and leaves no words behind', async () => {
    await openIssue()
    const dialog = await writeNote('Edit the note')
    await userEvent.type(dialog.getByRole('textbox'), '{Enter}of Ove Sprogøe')
    expect(reader.api.history.put).toEqual([])
    await userEvent.keyboard('{Control>}{Enter}{/Control}')
    await waitFor(() => expect(reader.marks).toMatchObject([{ page: 4, note: 'The harbour library\nof Ove Sprogøe' }]))
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull())

    await userEvent.click(panel().getByRole('button', { name: 'Actions for the bookmark of page 4' }))
    await userEvent.click(screen.getByRole('menuitem', { name: 'Edit the note' }))
    const again = within(await screen.findByRole('dialog', { name: 'Page 4' }))
    expect(again.queryByText('These words are not saved yet.')).toBeNull()
  })

  it('shows as writing on the ribbon, which opens it, also of a page alone, and offers to remove both', async () => {
    reader.stage = NARROW
    await openIssue({ reading: { page: 4, readAt: null, updatedAt: null } })
    const ribbon = await screen.findByRole('button', { name: 'Edit the note of page 4' })
    expect(sign(4)!.querySelectorAll('path')).toHaveLength(2)
    ribbon.focus()
    await userEvent.keyboard('{Enter}')
    const dialog = within(await screen.findByRole('dialog', { name: 'Page 4' }))
    expect(dialog.getByRole('textbox')).toHaveValue('The harbour library')
    await userEvent.keyboard('{Escape}')
    expect(ribbon).toHaveFocus()
    expect(reader.api.history.delete).toEqual([])

    await userEvent.click(ribbon)
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Remove the bookmark' }))
    await waitFor(() => expect(reader.marks).toEqual([]))
    expect(sign(4)).toBeNull()
    expect(screen.queryByRole('button', { name: 'Edit the note of page 4' })).toBeNull()
    await userEvent.click(await screen.findByRole('button', { name: 'Undo' }))
    await waitFor(() => expect(reader.marks).toMatchObject([{ page: 4, note: 'The harbour library' }]))
  })

  it('stays in the field when the server refuses it', async () => {
    await openIssue()
    const dialog = await writeNote('Edit the note')
    reader.refusal = { status: 500, message: 'Internal error' }
    await userEvent.type(dialog.getByRole('textbox'), '!')
    await userEvent.click(dialog.getByRole('button', { name: 'Save' }))

    expect(await dialog.findByRole('alert')).toHaveTextContent('The note could not be saved. Try again.')
    expect(dialog.getByRole('textbox')).toHaveValue('The harbour library!')
  })

  it('is shown whole when two joined notes are too long, and is saved once it is shorter', async () => {
    const joined = 'æ'.repeat(2100)
    reader.marks = [aBookmark(4, joined)]
    await openIssue()
    const dialog = await writeNote('Edit the note')
    expect(dialog.getByRole('textbox')).toHaveValue(joined)
    expect(dialog.getByRole('button', { name: 'Save' })).toBeDisabled()
    expect(dialog.getByRole('alert')).toHaveTextContent('A note holds 2,000 characters.')

    await userEvent.clear(dialog.getByRole('textbox'))
    await userEvent.type(dialog.getByRole('textbox'), 'Short')
    expect(dialog.getByRole('button', { name: 'Save' })).toBeEnabled()
  })
})

describe('the search beside the pages', () => {
  const found = [4, 9, 11].map(page => ({ page, line: [{ text: 'harbour', match: true }] }))

  beforeEach(() => { useLastSearchesStore.setState(useLastSearchesStore.getInitialState()) })

  it('has the focus in its field after a press on its tab, and on the tab after an arrow key', async () => {
    await openIssue()
    press('o')
    await userEvent.click(panel().getByRole('tab', { name: 'Search' }))
    expect(panel().getByRole('textbox', { name: 'Words on the pages' })).toHaveFocus()
    expect(panel().getByText('Words in quotation marks are found only next to each other.')).toBeVisible()

    await userEvent.click(panel().getByRole('tab', { name: 'Bookmarks' }))
    await userEvent.keyboard('{ArrowRight}')
    expect(panel().getByRole('tab', { name: 'Search' })).toHaveFocus()
  })

  it('tells the number of the finds once, and each step after it, round the last one to the first', async () => {
    reader.api.onGet('/api/reading/issues/issue-1/search').reply(200, { data: { total: 3, pages: found } })
    await openIssue()
    await userEvent.click(button('Search this issue'))
    await userEvent.keyboard('harbour{Enter}')
    const told = () => screen.getAllByRole('status').map(({ textContent }) => textContent).filter(text => /pages?$/.test(text!) && !/^\d+ finds? on/.test(text!))
    await waitFor(() => expect(told()).toHaveLength(1))
    const strip = within(screen.getByRole('group', { name: 'Finds' }))
    for (const step of ['1 of 3 pages', '2 of 3 pages', '3 of 3 pages', '1 of 3 pages']) {
      await userEvent.click(strip.getByRole('button', { name: 'Next find' }))
      expect(strip.getByRole('status')).toHaveTextContent(step)
    }
    expect(announced()).toHaveTextContent('Pages 4 and 5 of 12')
    await userEvent.click(strip.getByRole('button', { name: 'Previous find' }))
    expect(strip.getByRole('status')).toHaveTextContent('3 of 3 pages')
  })
})

describe('the list of bookmarks', () => {
  async function openList() {
    press('o')
    await userEvent.click(panel().getByRole('tab', { name: 'Bookmarks' }))
  }

  it('stands in the order of the pages, and a press opens the page', async () => {
    reader.marks = [aBookmark(4), aBookmark(9, 'The crossword')]
    await openIssue()
    await openList()
    const entries = within(await panel().findByRole('list', { name: 'Bookmarks' })).getAllByRole('button', { name: /^Page/ })
    expect(entries.map(({ textContent }) => textContent)).toEqual(['Page 4', 'Page 9The crossword'])

    await userEvent.click(entries[1])
    expect(announced()).toHaveTextContent('Pages 8 and 9 of 12, page 9 bookmarked')
    expect(entries[1]).toHaveAttribute('aria-current', 'page')
    expect(screen.getByRole('region', { name: /Sample Weekly/ })).toHaveFocus()
  })

  it('shows the small picture of a page whose bookmark has no note, and asks for no other', async () => {
    reader.marks = [aBookmark(4, 'The harbour library'), aBookmark(9), aBookmark(11)]
    useReaderViewStore.getState().choose('', { list: 'bookmarks' })
    await openIssue()
    press('o')
    const entry = (page: number) => panel().getByRole('button', { name: page === 4 ? /^Page 4/ : `Page ${page}` })
    await panel().findByRole('button', { name: 'Page 9' })
    await waitFor(() => expect(entry(9).querySelector('img')).not.toBeNull())
    await waitFor(() => expect(entry(11).querySelector('img')).not.toBeNull())
    expect(entry(4).querySelector('img')).toBeNull()
    const small = reader.api.history.get.filter(({ params }) => (params as { width?: number } | undefined)?.width === 240)
    expect(small.map(({ url }) => url).filter(url => /\/pages\/(?:4|9|11)$/.test(url!))).toEqual([
      '/api/reading/issues/issue-1/pages/9',
      '/api/reading/issues/issue-1/pages/11',
    ])
  })

  it('names no key to a finger while it is empty', async () => {
    vi.stubGlobal('matchMedia', (query: string) => ({
      matches: query === '(pointer: coarse)',
      media: query,
      addEventListener: () => undefined,
      removeEventListener: () => undefined,
    }))
    await openIssue()
    press('o')
    await userEvent.click(panel().getByRole('tab', { name: 'Bookmarks' }))
    expect(await panel().findByText('No bookmarks yet. While you read, press the ribbon in the upper bar, or select words to highlight them.')).toBeVisible()
  })

  it('opens the last page for a mark that a shorter file left past the end, and removes it by its own number', async () => {
    reader.marks = [aBookmark(40)]
    await openIssue()
    await openList()
    await userEvent.click(await panel().findByRole('button', { name: 'Page 40' }))
    expect(announced()).toHaveTextContent('Page 12 of 12')

    await userEvent.click(panel().getByRole('button', { name: 'Actions for the bookmark of page 40' }))
    await userEvent.click(screen.getByRole('menuitem', { name: 'Remove the bookmark' }))
    await waitFor(() => expect(reader.marks).toEqual([]))
    expect(reader.api.history.delete[0].url).toBe('/api/reading/issues/issue-1/bookmarks/40')
    expect(panel().getByText('No bookmarks yet. While you read, press the ribbon in the upper bar or the key B, or select words to highlight them.')).toBeVisible()
  })

  it('offers to load again after a failure', async () => {
    // The client asks once more by itself.
    reader.unreadable = 2
    reader.marks = [aBookmark(4)]
    await openIssue()
    await openList()
    expect(await panel().findByText('The bookmarks could not be loaded.', {}, { timeout: 4000 })).toBeVisible()
    await userEvent.click(panel().getByRole('button', { name: 'Retry' }))
    expect(await panel().findByRole('button', { name: 'Page 4' })).toBeVisible()
  })
})

describe('the overview of all pages', () => {
  it('marks the shown and the bookmarked pages, and a press opens a page', async () => {
    reader.marks = [aBookmark(4)]
    await openIssue()
    await userEvent.click(button('Pages and bookmarks'))
    expect(panel().getByRole('button', { name: 'Page 1' })).toHaveAttribute('aria-current', 'page')
    expect(await panel().findByRole('button', { name: 'Page 4, bookmarked' })).not.toHaveAttribute('aria-current')

    await userEvent.click(panel().getByRole('button', { name: 'Page 9' }))
    expect(announced()).toHaveTextContent('Pages 8 and 9 of 12')
    expect(panel().getByRole('button', { name: 'Page 8' })).toHaveAttribute('aria-current', 'page')
    expect(panel().getByRole('button', { name: 'Page 9' })).toHaveAttribute('aria-current', 'page')
  })

  it('is walked with the arrows, and Backspace leads back from there until no jump is left', async () => {
    await openIssue()
    press('o')
    expect(panel().getByRole('button', { name: 'Page 1' })).toHaveFocus()
    press('End')
    expect(panel().getByRole('button', { name: 'Page 12' })).toHaveFocus()
    // The arrows of the overview turn no page.
    expect(announced()).toHaveTextContent('Page 1 of 12')

    await userEvent.keyboard('{Enter}')
    expect(announced()).toHaveTextContent('Page 12 of 12')
    expect(button('Back to page 1')).toBeInTheDocument()
    expect(panel().getByRole('button', { name: 'Page 12' })).toHaveFocus()

    press('Backspace')
    expect(announced()).toHaveTextContent('Page 1 of 12')
    expect(screen.queryByRole('button', { name: /^Back to page/ })).toBeNull()
    press('Backspace')
    expect(announced()).toHaveTextContent('Page 1 of 12')
    expect(screen.queryByText('Reading home')).toBeNull()
  })

  it('has the shown page in the tab order while the focus is elsewhere', async () => {
    await openIssue()
    await userEvent.click(button('Pages and bookmarks'))
    for (let turn = 0; turn < 3; turn++) press('ArrowRight')
    expect(announced()).toHaveTextContent('Pages 6 and 7 of 12')
    expect(panel().getByRole('button', { name: 'Page 6' })).toHaveAttribute('tabindex', '0')
    expect(panel().getByRole('button', { name: 'Page 1' })).toHaveAttribute('tabindex', '-1')
  })

  it('keeps the place of a picture that failed, which can be pressed', async () => {
    reader.api.onGet(/\/pages\/\d+$/).reply(({ params }) => (
      (params as { width: number }).width === 240 ? [500] : [200, new Blob(['jpeg'])]
    ))
    await openIssue()
    press('o')
    await waitFor(() => expect(reader.api.history.get.some(({ params }) => params?.width === 240)).toBe(true))
    await userEvent.click(panel().getByRole('button', { name: 'Page 4' }))
    expect(announced()).toHaveTextContent('Pages 4 and 5 of 12')
  })
})

describe('the panel', () => {
  it('opens at the list that was shown last, and its buttons close it or change the tab', async () => {
    await openIssue()
    await userEvent.click(button('Pages and bookmarks'))
    expect(panel().getByRole('tab', { name: 'Pages' })).toHaveAttribute('aria-selected', 'true')
    await userEvent.click(panel().getByRole('tab', { name: 'Bookmarks' }))

    await userEvent.click(button('Search this issue'))
    expect(panel().getByRole('tab', { name: 'Search' })).toHaveAttribute('aria-selected', 'true')
    expect(panel().getByRole('textbox', { name: 'Words on the pages' })).toHaveFocus()
    expect(button('Search this issue')).toHaveAttribute('aria-expanded', 'true')
    expect(button('Pages and bookmarks')).toHaveAttribute('aria-expanded', 'false')

    await userEvent.click(button('Pages and bookmarks'))
    expect(panel().getByRole('tab', { name: 'Bookmarks' })).toHaveAttribute('aria-selected', 'true')
    await userEvent.click(button('Pages and bookmarks'))
    expect(screen.queryByRole('complementary')).toBeNull()
  })

  it('covers the pages of a narrow reader and closes after a choice', async () => {
    reader.stage = NARROW
    await openIssue()
    await userEvent.click(button('Pages and bookmarks'))
    await userEvent.click(panel().getByRole('button', { name: 'Page 4' }))
    expect(screen.queryByRole('complementary')).toBeNull()
    expect(announced()).toHaveTextContent('Page 4 of 12')
  })

  it('gives the focus back to the button that a key pressed, and to the pages after O or a choice', async () => {
    await openIssue({ reading: { page: 4, readAt: null, updatedAt: null } })
    const pages = screen.getByRole('region', { name: /Sample Weekly/ })
    const openWith = async (name: string) => {
      button(name).focus()
      await userEvent.keyboard('{Enter}')
      expect(screen.getByRole('complementary')).toContainElement(document.activeElement as HTMLElement)
    }
    for (const name of ['Pages and bookmarks', 'Search this issue']) {
      await openWith(name)
      await userEvent.keyboard('{Escape}')
      expect(screen.queryByRole('complementary')).toBeNull()
      expect(button(name)).toHaveFocus()
    }

    pages.focus()
    press('o')
    await userEvent.keyboard('{Escape}')
    expect(pages).toHaveFocus()

    await openWith('Pages and bookmarks')
    await userEvent.keyboard('{End}{Enter}')
    expect(announced()).toHaveTextContent('Page 12 of 12')
    await userEvent.keyboard('{Escape}')
    expect(screen.queryByRole('complementary')).toBeNull()
    expect(pages).toHaveFocus()

    await userEvent.click(button('Pages and bookmarks'))
    await userEvent.click(button('Pages and bookmarks'))
    expect(pages).toHaveFocus()
  })

  it('gives the focus back from over the pages of a narrow reader, which take none as long as it is there', async () => {
    reader.stage = NARROW
    await openIssue()
    button('Pages and bookmarks').focus()
    await userEvent.keyboard('{Enter}')
    expect(document.querySelector('[inert]')).toContainElement(screen.getByRole('button', { name: 'Pages and bookmarks', hidden: true }))
    await userEvent.keyboard('{Escape}')
    expect(button('Pages and bookmarks')).toHaveFocus()
  })

  it('closes with Escape and with O before the issue does', async () => {
    await openIssue()
    press('o')
    press('Escape')
    expect(screen.queryByRole('complementary')).toBeNull()
    press('o')
    press('o')
    expect(screen.queryByRole('complementary')).toBeNull()
    expect(screen.queryByText('Reading home')).toBeNull()
  })
})

describe('the way back after a jump', () => {
  beforeEach(() => { vi.useFakeTimers({ shouldAdvanceTime: true }) })
  afterEach(() => { vi.useRealTimers() })

  it('leaves a look at the last page unread and the member at page 12', async () => {
    await openIssue({ ...HUNDRED_PAGES, reading: { page: 10, readAt: null, updatedAt: null } })
    press('ArrowRight')
    await act(() => vi.advanceTimersByTimeAsync(1000))
    expect(reader.reports()).toEqual([12])

    press('End')
    expect(announced()).toHaveTextContent('Page 100 of 100')
    await act(() => vi.advanceTimersByTimeAsync(3000))
    expect(reader.reports()).toEqual([12])

    press('Backspace')
    expect(announced()).toHaveTextContent('Pages 12 and 13 of 100')
    await act(() => vi.advanceTimersByTimeAsync(3000))
    expect(new Set(reader.reports())).toEqual(new Set([12]))
  })
})

describe('a longer look at another page', () => {
  beforeEach(() => { vi.useFakeTimers({ shouldAdvanceTime: true }) })
  afterEach(() => { vi.useRealTimers() })

  /** The report follows the change of the page a second later. */
  const pass = async (ms: number) => {
    await act(() => vi.advanceTimersByTimeAsync(ms))
    await act(() => vi.advanceTimersByTimeAsync(1100))
  }

  it('makes it the place where the member reads, and the way back restores the one before', async () => {
    await openIssue({ ...HUNDRED_PAGES, reading: { page: 10, readAt: null, updatedAt: null } })
    act(() => { fireEvent.keyDown(screen.getByRole('slider', { name: 'Page' }), { key: 'PageUp' }) })
    const jumped = Number(/\d+/.exec(announced().textContent!)![0])
    expect(jumped).toBeGreaterThan(11)
    await pass(15_000)
    expect(reader.reports()).toEqual([])
    await pass(5_000)
    expect(reader.reports()).toEqual([jumped])

    press('Backspace')
    await pass(1000)
    expect(reader.reports().at(-1)).toBe(10)
  })

  it('calls no issue read at its last page', async () => {
    await openIssue({ ...HUNDRED_PAGES, reading: { page: 10, readAt: null, updatedAt: null } })
    press('End')
    await pass(60_000)
    expect(reader.reports()).toEqual([])
  })

  it('counts for a page that a search result opened, too', async () => {
    await openIssue(HUNDRED_PAGES, '?page=40')
    await pass(20_000)
    expect(reader.reports()).toEqual([40])
  })
})

describe('the issues beside this one', () => {
  const NEIGHBOURS = {
    previous: { publicId: 'issue-0', kind: 'magazine', designation: known({ week: 50, year: 2026 }) },
    next: { publicId: 'issue-2', kind: 'magazine', designation: known({ week: 52, year: 2026 }) },
  } as const

  it('are offered on the first and the last page, and keys still end there', async () => {
    await openIssue(NEIGHBOURS)
    expect(button('Previous issue Week 50, 2026')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /^Next issue/ })).toBeNull()
    press('ArrowLeft')
    expect(announced()).toHaveTextContent('Page 1 of 12')

    press('End')
    expect(button('Next issue Week 52, 2026')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /^Previous issue/ })).toBeNull()
    press('ArrowRight')
    expect(announced()).toHaveTextContent('Page 12 of 12')
  })

  it('leave the focus to the pages when they go with their page', async () => {
    await openIssue({ ...NEIGHBOURS, reading: { page: 12, readAt: null, updatedAt: null } })
    act(() => button(/^Next issue/).focus())
    press('ArrowLeft')
    expect(screen.queryByRole('button', { name: /^Next issue/ })).toBeNull()
    expect(screen.getByRole('region', { name: /Sample Weekly/ })).toHaveFocus()
  })

  it('take the place of this one in the history, where the member stopped in them, and keep full screen', async () => {
    reader.api.onGet('/api/reading/issues/issue-2').reply(200, {
      data: { ...ISSUE, publicId: 'issue-2', designation: NEIGHBOURS.next.designation, reading: { page: 7, readAt: null, updatedAt: null } },
    })
    await openIssue(NEIGHBOURS)
    press('f')
    press('End')
    await userEvent.click(button(/^Next issue/))

    expect(await screen.findByRole('region', { name: 'Sample Weekly, Week 52, 2026' })).toHaveFocus()
    expect(announced()).toHaveTextContent('Pages 6 and 7 of 12')
    expect(button('Leave full screen')).toBeInTheDocument()
    press('Escape')
    press('Escape')
    expect(screen.getByText('Reading home')).toBeVisible()
  })
})

describe('the panel View', () => {
  const choose = async (name: string) => {
    await userEvent.click(button('View'))
    await userEvent.click(screen.getByRole('radio', { name }))
    await userEvent.keyboard('{Escape}')
  }

  it('keeps the layout, the size and the paper for every issue of the account on this device', async () => {
    useAuthStore.setState({ user: { publicId: 'ghita', email: 'ghita@baander.app', name: 'Ghita Nørby', roles: [] } })
    await openIssue()
    await choose('One page')
    await choose('Fit width')
    await choose('Warm')
    press('ArrowRight')
    press('PageDown')
    press('PageDown')
    expect(announced()).toHaveTextContent(/^Page \d+ of 12$/)
    expect(screen.getByRole('region', { name: /Sample Weekly/ })).toHaveAttribute('data-paper', 'warm')
    expect(useReaderViewStore.getState().views).toEqual({
      ghita: { layout: 'one', fit: 'width', paper: 'warm', list: 'pages' },
    })
    useAuthStore.setState(useAuthStore.getInitialState())
  })

  it('has the download and full screen where the upper bar has no room for them', async () => {
    reader.stage = { width: 390, height: 800 }
    await openIssue()
    expect(screen.queryByRole('button', { name: 'Full screen' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Download the file' })).toBeNull()
    await userEvent.click(button('View'))
    expect(screen.getByRole('button', { name: 'Download the file' })).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Full screen' }))
    expect(screen.queryByRole('dialog')).toBeNull()
    await userEvent.click(button('View'))
    expect(screen.getByRole('button', { name: 'Leave full screen' })).toBeInTheDocument()
  })

  it('stays open after a choice, and its groups are one stop each, in which the arrows choose', async () => {
    await openIssue()
    await userEvent.click(button('View'))
    act(() => screen.getByRole('radio', { name: 'Two where they fit' }).focus())
    await userEvent.keyboard('{ArrowRight}')
    expect(screen.getByRole('radio', { name: 'One page' })).toHaveFocus()
    expect(screen.getByRole('radio', { name: 'One page' })).toBeChecked()
    // The pairs have gone with the second page.
    expect(screen.queryByRole('switch', { name: 'Move pairs by one page' })).toBeNull()
    await userEvent.tab()
    expect(screen.getByRole('switch', { name: 'Read as text' })).toHaveFocus()
    await userEvent.tab()
    expect(screen.getByRole('radio', { name: 'Fit page' })).toHaveFocus()
    await userEvent.tab()
    expect(screen.getByRole('radio', { name: 'As printed' })).toHaveFocus()
    expect(screen.getByRole('radio', { name: 'Inverted, photos too' })).toBeVisible()
  })

  it('says how large an enlarged page is, and either size leads back', async () => {
    await openIssue()
    press('+')
    press('+')
    await userEvent.click(button('View'))
    const size = screen.getByRole('radiogroup', { name: /^Size, 1[0-9]{2}\s%$/ })
    expect(within(size).queryByRole('radio', { checked: true })).toBeNull()
    await userEvent.click(within(size).getByRole('radio', { name: 'Fit page' }))
    expect(within(screen.getByRole('radiogroup', { name: 'Size' })).getByRole('radio', { checked: true })).toHaveAccessibleName('Fit page')
  })

  it.each([
    ['a phone', 390, ['', '', '']],
    ['a small tablet', 596, ['Search', 'Pages', 'View']],
    ['a window of middle width', 700, ['Search', 'Pages', 'View', '', '']],
    ['a phone held sideways', 844, ['Search', 'Pages', 'View', 'Download', 'Full screen']],
  ])('has as many words in the upper bar as there is room for on %s, those that lead somewhere first', async (_, width, words) => {
    reader.stage = { width, height: 800 }
    await openIssue()
    const names = ['Search this issue', 'Pages and bookmarks', 'View', 'Download the file', 'Full screen']
    expect(names.flatMap(name => screen.queryByRole('button', { name })?.textContent ?? [])).toEqual(words)
  })

  it('has a heading, whose parts stand below it', async () => {
    await openIssue()
    await userEvent.click(button('View'))
    const headings = within(screen.getByRole('dialog', { name: 'View' })).getAllByRole('heading')
    expect(headings.map(({ tagName, textContent }) => `${tagName} ${textContent}`).slice(0, 2)).toEqual(['H2 View', 'H3 Pages'])
  })

  it('has words in the upper bar where there is room, and the keys in the tooltips', async () => {
    await openIssue()
    expect(['Search this issue', 'Pages and bookmarks', 'View', 'Download the file', 'Full screen'].map(name => button(name).textContent))
      .toEqual(['Search', 'Pages', 'View', 'Download', 'Full screen'])
    expect(button('Pages and bookmarks')).toHaveAttribute('aria-keyshortcuts', 'O')
    expect(button('Back')).toHaveAttribute('aria-keyshortcuts', 'Escape')
  })

  it('ends with the help of the keys, which gives the focus back to what opened the panel', async () => {
    await openIssue()
    button('View').focus()
    await userEvent.keyboard('{Enter}')
    await userEvent.click(screen.getByRole('button', { name: 'Help' }))
    const help = await screen.findByRole('dialog', { name: 'Keyboard shortcuts' })
    expect(within(help).getAllByRole('heading', { level: 3 })[0]).toHaveTextContent('Reading')
    expect(screen.queryByRole('dialog', { name: 'View' })).toBeNull()
    await userEvent.keyboard('{Escape}')
    expect(screen.queryByRole('dialog')).toBeNull()
    expect(button('View')).toHaveFocus()
  })

  it.each([
    ['an issue', {}, ['Double tap on a column', 'Hold a word']],
    ['a comic', COMIC, ['Double tap']],
  ])('ends with the help of the gestures of %s for a finger', async (_, changes, own) => {
    vi.stubGlobal('matchMedia', (query: string) => ({
      matches: query === '(pointer: coarse)',
      media: query,
      addEventListener: () => undefined,
      removeEventListener: () => undefined,
    }))
    await openIssue(changes)
    await userEvent.click(button('View'))
    await userEvent.click(screen.getByRole('button', { name: 'Help' }))
    const help = within(await screen.findByRole('dialog', { name: 'Reading by touch' }))
    const hands = help.getAllByRole('term').map(({ textContent }) => textContent)
    expect(hands).toEqual(expect.arrayContaining(['Tap at the left or right edge', 'Tap in the middle', ...own]))
    expect(hands.includes('Hold a word')).toBe(own.includes('Hold a word'))
  })

  it('leaves the keys to its entries while it is open', async () => {
    await openIssue()
    await userEvent.click(button('View'))
    press('b')
    press('Backspace')
    expect(reader.api.history.put).toEqual([])
    expect(screen.queryByText('Reading home')).toBeNull()
  })
})
