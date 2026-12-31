import { act, fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { aBookmark, aHighlight } from '../../__tests__/fixtures'
import { announced, isCovered, press, readerHarness, SAMPLE_WORDS, WORDS_PATH } from '../../__tests__/reader-harness'

const reader = readerHarness()
const { openIssue } = reader

/** One page of 600 by 800 px that fills the stage, with "The harbour libra-" at 400 px and "ry opens again" at 480 px. */
const PAGE_4 = { reading: { page: 4, readAt: null, updatedAt: null } }
const THE = [100, 420]
const HARBOUR = [220, 420]
const OPENS = [220, 500]
const BESIDE = [30, 200]
const NOTHING = 'This page has no text to select.'

const writeText = vi.fn<(text: string) => Promise<void>>(() => Promise.resolve())
const copied = () => writeText.mock.lastCall?.[0]

const pages = () => screen.getByRole('region', { name: /Sample Weekly/ })
const stage = () => document.querySelector('[data-page="4"]')!.parentElement!.parentElement!.parentElement!
const bar = (name = 'Selected words') => within(screen.getByRole('toolbar', { name }))
const selected = () => document.querySelectorAll('[data-page="4"] [data-selected-words] span')
const drawn = (page = 4) => [...document.querySelectorAll(`[data-page="${page}"] [data-highlight]`)]
  .map(highlight => highlight.getAttribute('data-highlight'))
const askedForWords = () => reader.api.history.get.map(({ url }) => url ?? '').filter(url => WORDS_PATH.test(url))

function point(kind: 'pointerDown' | 'pointerMove' | 'pointerUp', [clientX, clientY]: number[], pointerType: string) {
  fireEvent[kind](stage(), { clientX, clientY, pointerType, pointerId: 1, button: 0 })
}

function drag(from: number[], to: number[], pointerType = 'mouse') {
  point('pointerDown', from, pointerType)
  point('pointerMove', to, pointerType)
  point('pointerUp', to, pointerType)
}

function click(at: number[], pointerType = 'mouse') {
  point('pointerDown', at, pointerType)
  point('pointerUp', at, pointerType)
}

/** Opens page 4 and waits for its words. */
async function openWords(changes: Parameters<typeof openIssue>[0] = {}, search = '') {
  await openIssue({ ...PAGE_4, ...changes }, search)
  await waitFor(() => expect(askedForWords().some(url => url.includes('/pages/4/words'))).toBe(true))
  await act(async () => { await Promise.resolve() })
  await screen.findByRole('img', { name: 'Page 4' })
}

beforeEach(() => {
  reader.stage = { width: 600, height: 800 }
  writeText.mockClear()
  Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
})

describe('selecting with a mouse', () => {
  it('takes the words that the drag goes over, backwards too, and copies them without the breaks of the lines', async () => {
    await openWords()
    drag(OPENS, HARBOUR)
    expect(selected()).toHaveLength(2)

    await userEvent.click(bar().getByRole('button', { name: 'Copy' }))
    expect(copied()).toBe('harbour library opens')
    expect(await screen.findByText('Copied')).toBeVisible()

    writeText.mockClear()
    fireEvent.keyDown(pages(), { key: 'c', ctrlKey: true })
    expect(copied()).toBe('harbour library opens')
  })

  it('shows the bar once the hand lets go, and a press elsewhere ends the selection and does nothing else', async () => {
    await openWords()
    point('pointerDown', THE, 'mouse')
    point('pointerMove', HARBOUR, 'mouse')
    expect(screen.queryByRole('toolbar')).toBeNull()
    point('pointerUp', HARBOUR, 'mouse')
    expect(bar().getByRole('button', { name: 'Note' })).toBeEnabled()

    click(BESIDE)
    expect(screen.queryByRole('toolbar')).toBeNull()
    expect(selected()).toHaveLength(0)
    expect(announced()).toHaveTextContent('Page 4 of 12')
  })

  it('moves a page that is larger than the window from anywhere else', async () => {
    await openWords()
    for (let zoom = 0; zoom < 4; zoom++) press('+')
    const place = () => document.querySelector<HTMLElement>('[data-page="4"]')!.parentElement!.style.transform
    const before = place()
    drag([300, 300], [260, 260])
    expect(place()).not.toBe(before)
    expect(selected()).toHaveLength(0)
  })

  it('leaves a drag to the page while the words are on their way, and says nothing', async () => {
    reader.api.onGet(WORDS_PATH).reply(() => new Promise(() => undefined))
    await openIssue(PAGE_4)
    await screen.findByRole('img', { name: 'Page 4' })
    drag(THE, OPENS)
    expect(screen.queryByRole('toolbar')).toBeNull()
    expect(screen.queryByText(/words of this page/)).toBeNull()
  })

  it('still zooms with a double click and selects no word', async () => {
    await openWords()
    click(HARBOUR)
    click(HARBOUR)
    expect(selected()).toHaveLength(0)
    expect(document.querySelector<HTMLElement>('[data-page="4"]')!.parentElement!.style.width).toBe('1500px')
  })

  it('has the shape of a text cursor over words, of a finger over a highlight, and none beside them', async () => {
    reader.marks = [aHighlight(4, { lines: [[1000, 6000, 2667, 6500]] })]
    await openWords()
    await waitFor(() => expect(drawn()).toEqual(['yellow']))
    const under = (at: number[]) => {
      point('pointerMove', at, 'mouse')
      return stage().getAttribute('data-under')
    }
    expect([under(HARBOUR), under([100, 500]), under(BESIDE)]).toEqual(['word', 'highlight', ''])
  })
})

describe('selecting with a finger', () => {
  beforeEach(() => { vi.useFakeTimers({ shouldAdvanceTime: true }) })
  afterEach(() => { vi.useRealTimers() })

  it('takes the word that it rests on, and more while it moves on', async () => {
    await openWords()
    point('pointerDown', HARBOUR, 'touch')
    act(() => { vi.advanceTimersByTime(500) })
    expect(selected()).toHaveLength(1)
    point('pointerMove', OPENS, 'touch')
    expect(selected()).toHaveLength(2)
    point('pointerUp', OPENS, 'touch')
    expect(bar().getByRole('button', { name: 'Copy' })).toBeEnabled()
    expect(announced()).toHaveTextContent('Page 4 of 12')
  })

  it('changes the ends of its selection with the handles, which may cross', async () => {
    await openWords()
    point('pointerDown', HARBOUR, 'touch')
    act(() => { vi.advanceTimersByTime(500) })
    point('pointerUp', HARBOUR, 'touch')

    const handle = document.querySelector('[data-handle="start"]')!
    const [x, y] = [160, 440]
    fireEvent.pointerDown(handle, { clientX: x, clientY: y, pointerId: 1 })
    fireEvent.pointerMove(handle, { clientX: x + 60, clientY: y + 80, pointerId: 1 })
    expect(screen.queryByRole('toolbar')).toBeNull()
    fireEvent.pointerUp(handle, { clientX: x + 60, clientY: y + 80, pointerId: 1 })
    fireEvent.click(bar().getByRole('button', { name: 'Copy' }))
    expect(copied()).toBe('harbour library opens')
  })

  it('turns the page when it does not rest', async () => {
    await openWords()
    point('pointerDown', [500, 420], 'touch')
    point('pointerMove', [300, 420], 'touch')
    point('pointerUp', [300, 420], 'touch')
    expect(announced()).toHaveTextContent('Page 5 of 12')
    act(() => { vi.advanceTimersByTime(600) })
    expect(screen.queryByRole('toolbar')).toBeNull()
  })

  it('says that a page has no text when it is tried, and not while the page is read', async () => {
    await openIssue({ ...PAGE_4, hasText: false })
    await screen.findByRole('img', { name: 'Page 4' })
    drag(THE, OPENS)
    click(THE, 'touch')
    act(() => { vi.advanceTimersByTime(1000) })
    expect(screen.queryByText(NOTHING)).toBeNull()

    point('pointerDown', THE, 'touch')
    act(() => { vi.advanceTimersByTime(500) })
    expect(await screen.findByText(NOTHING)).toBeVisible()
    point('pointerUp', THE, 'touch')
    expect(askedForWords()).toEqual([])
  })
})

describe('selecting with the keyboard', () => {
  const spoken = () => screen.getAllByRole('status').map(({ textContent }) => textContent!.replace('\u00a0', ''))
  const shiftPress = (key: string) => fireEvent.keyDown(document.activeElement!, { key, shiftKey: true })

  it('leads from a word cursor to a stored highlight, ahead of the global shortcuts', async () => {
    await openWords()
    await waitFor(() => {
      press('Enter')
      expect(document.querySelector('[data-word-cursor]')).not.toBeNull()
    })
    press('ArrowRight')
    expect(spoken()).toContain('harbour')
    expect(announced()).toHaveTextContent('Page 4 of 12')
    shiftPress('ArrowDown')
    expect(spoken()).toContain('opens, 4 words selected')

    press('Enter')
    expect(bar().getByRole('button', { name: 'Copy' })).toHaveFocus()
    press('ArrowRight')
    await waitFor(() => expect(bar().getByRole('button', { name: 'Yellow highlight' })).toHaveFocus())
    press('ArrowRight')
    await waitFor(() => expect(bar().getByRole('button', { name: 'Green highlight' })).toHaveFocus())
    await userEvent.keyboard('{Enter}')

    expect(screen.queryByRole('toolbar')).toBeNull()
    expect(pages()).toHaveFocus()
    await waitFor(() => expect(reader.marks).toMatchObject([
      { page: 4, text: 'harbour library opens', color: 'green', lines: [[3000, 5000, 6667, 5500], [1000, 6000, 4667, 6500]] },
    ]))
    expect(drawn()).toEqual(['green'])
    await waitFor(() => expect(spoken()).toContain('Highlighted in green'))
  })

  it('puts the cursor on the words once they come, unless the member has gone on', async () => {
    let answer = () => {}
    const holdWords = () => {
      const gate = new Promise<void>(resolve => { answer = resolve })
      reader.api.onGet(WORDS_PATH).reply(async () => {
        await gate
        return [200, { data: { page: 4, matches: 0, words: SAMPLE_WORDS } }]
      })
    }
    const cursor = () => document.querySelector('[data-word-cursor]')
    holdWords()
    await openIssue(PAGE_4)
    await screen.findByRole('img', { name: 'Page 4' })
    press('Enter')
    press('ArrowRight')
    press('ArrowLeft')
    expect(announced()).toHaveTextContent('Page 4 of 12')
    answer()
    await waitFor(() => {
      expect(cursor()).toBeNull()
      drag(THE, HARBOUR)
      expect(selected()).toHaveLength(1)
    })

    press('Escape')
    holdWords()
    press('ArrowRight')
    await screen.findByRole('img', { name: 'Page 5' })
    press('Enter')
    expect(cursor()).toBeNull()
    answer()
    await waitFor(() => expect(cursor()).not.toBeNull())
    expect(screen.queryByText(NOTHING)).toBeNull()
  })

  it('ends the selection with Escape, then the cursor, then leaves the issue', async () => {
    await openWords()
    await waitFor(() => {
      press('Enter')
      expect(document.querySelector('[data-word-cursor]')).not.toBeNull()
    })
    shiftPress('ArrowRight')
    expect(screen.getByRole('toolbar')).toBeInTheDocument()

    press('Escape')
    expect(screen.queryByRole('toolbar')).toBeNull()
    expect(document.querySelector('[data-word-cursor]')).not.toBeNull()
    press('Escape')
    expect(document.querySelector('[data-word-cursor]')).toBeNull()
    expect(screen.queryByText('Reading home')).toBeNull()
    press('Escape')
    expect(screen.getByText('Reading home')).toBeVisible()
  })

  it('opens the bar of the highlight under the cursor, and that of the word where there is none', async () => {
    reader.marks = [aHighlight(4, { color: 'pink', lines: [[1000, 5000, 2667, 5500]] })]
    await openWords()
    await waitFor(() => {
      press('Enter')
      expect(document.querySelector('[data-word-cursor]')).not.toBeNull()
    })
    press('Enter')
    expect(bar('Pink highlight').getByRole('button', { name: 'Pink highlight' })).toHaveAttribute('aria-pressed', 'true')
    press('Escape')
    expect(screen.queryByRole('toolbar')).toBeNull()
    // The cursor is still on the highlight, and goes on to a word beside it.
    press('ArrowRight')
    press('Enter')
    expect(bar().getByRole('button', { name: 'Copy' })).toHaveFocus()
    expect(selected()).toHaveLength(1)
  })

  it('says that a page has no text when it is asked', async () => {
    reader.words.set(4, [])
    await openWords()
    expect(screen.queryByText(NOTHING)).toBeNull()
    await waitFor(() => {
      press('Enter')
      expect(screen.getByText(NOTHING)).toBeVisible()
    })
  })
})

describe('a highlight', () => {
  const highlight = aHighlight(4, { note: 'For Ghita', lines: [[1000, 5000, 6667, 5500]] })

  it('shows at once, and its words are selected again when the server refuses it', async () => {
    await openWords()
    drag(THE, HARBOUR)
    let answer = () => {}
    reader.gate = new Promise(resolve => { answer = resolve })
    reader.refusal = { status: 500, message: 'Internal error' }
    await userEvent.click(bar().getByRole('button', { name: 'Blue highlight' }))
    expect(drawn()).toEqual(['blue'])
    expect(selected()).toHaveLength(0)

    answer()
    expect(await screen.findByText('The passage could not be highlighted. Try again.')).toBeVisible()
    expect(drawn()).toEqual([])
    expect(selected()).toHaveLength(1)
    expect(bar().getByRole('button', { name: 'Blue highlight' })).toBeEnabled()
  })

  it('is not added twice when its answer was lost', async () => {
    await openWords()
    drag(THE, HARBOUR)
    reader.api.onPost(/highlights$/).reply(config => {
      const sent = JSON.parse(config.data as string) as object
      reader.marks = [aHighlight(4, { ...sent, note: null })]
      return [503]
    })
    const handlers = (reader.api as unknown as { handlers: { method?: string; url?: unknown }[] }).handlers
    handlers.unshift(handlers.pop()!)
    await userEvent.click(bar().getByRole('button', { name: 'Yellow highlight' }))

    await waitFor(() => expect(reader.marks).toHaveLength(1))
    await act(async () => { await new Promise(resolve => { setTimeout(resolve, 50) }) })
    expect(reader.api.history.post).toHaveLength(1)
    expect(screen.queryByText(/could not be highlighted/)).toBeNull()
    expect(drawn()).toEqual(['yellow'])
  })

  it('opens its bar with a press, which goes ahead of the controls, with its color chosen and its note', async () => {
    reader.marks = [highlight]
    await openWords()
    await waitFor(() => expect(drawn()).toEqual(['yellow']))
    click(HARBOUR, 'touch')
    const opened = bar('Yellow highlight')
    expect(opened.getByRole('button', { name: 'Yellow highlight' })).toHaveAttribute('aria-pressed', 'true')
    expect(opened.getByRole('button', { name: 'Pink highlight' })).toHaveAttribute('aria-pressed', 'false')
    expect(opened.getByText('For Ghita')).toBeVisible()
    expect(opened.getByRole('button', { name: 'Edit the note' })).toBeEnabled()
    expect(pages()).not.toHaveAttribute('data-rested')

    await userEvent.click(opened.getByRole('button', { name: 'Pink highlight' }))
    expect(screen.queryByRole('toolbar')).toBeNull()
    expect(drawn()).toEqual(['pink'])
    await waitFor(() => expect(reader.marks).toMatchObject([{ color: 'pink', note: 'For Ghita' }]))
  })

  it('is removed from its bar, and Undo brings it back with its color and its note', async () => {
    reader.marks = [highlight]
    await openWords()
    await waitFor(() => expect(drawn()).toEqual(['yellow']))
    click(HARBOUR)
    await userEvent.click(bar('Yellow highlight').getByRole('button', { name: 'Remove the highlight' }))
    expect(drawn()).toEqual([])
    expect(await screen.findByText('The highlight on page 4 was removed')).toBeVisible()
    expect(reader.marks).toEqual([])

    await userEvent.click(screen.getByRole('button', { name: 'Undo' }))
    await waitFor(() => expect(reader.marks).toMatchObject([
      { page: 4, text: highlight.text, color: 'yellow', lines: highlight.lines, note: 'For Ghita' },
    ]))
    expect(drawn()).toEqual(['yellow'])
  })

  it('is made in yellow by a note that is saved, and by none that is cancelled', async () => {
    await openWords()
    drag(THE, HARBOUR)
    await userEvent.click(bar().getByRole('button', { name: 'Note' }))
    await userEvent.type(await screen.findByRole('textbox', { name: 'Note' }), 'For Ove')
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }))
    expect(reader.api.history.post).toEqual([])
    expect(drawn()).toEqual([])

    await userEvent.click(bar().getByRole('button', { name: 'Note' }))
    const field = await screen.findByRole('textbox', { name: 'Note' })
    await userEvent.type(field, 'For Ove')
    reader.refusal = { status: 500, message: 'Internal error' }
    await userEvent.click(screen.getByRole('button', { name: 'Save' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('The passage could not be highlighted. Try again.')
    expect(field).toHaveValue('For Ove')
    expect(selected()).toHaveLength(1)

    reader.refusal = null
    await userEvent.click(screen.getByRole('button', { name: 'Save' }))
    expect(await screen.findByText('The note was saved')).toBeVisible()
    expect(reader.marks).toMatchObject([{ page: 4, text: 'The harbour', color: 'yellow', note: 'For Ove' }])
    expect(screen.queryByRole('dialog')).toBeNull()
    expect(selected()).toHaveLength(0)
  })

  it('can be changed before the server has answered for it', async () => {
    await openWords()
    drag(THE, HARBOUR)
    let answer = () => {}
    reader.gate = new Promise(resolve => { answer = resolve })
    await userEvent.click(bar().getByRole('button', { name: 'Yellow highlight' }))
    click(HARBOUR)
    await userEvent.click(bar('Yellow highlight').getByRole('button', { name: 'Green highlight' }))
    expect(drawn()).toEqual(['green'])
    answer()
    await waitFor(() => expect(reader.marks).toMatchObject([{ color: 'green' }]))
    expect(drawn()).toEqual(['green'])
  })

  it('ends its bar when its page leaves the sight', async () => {
    reader.marks = [highlight]
    await openWords()
    await waitFor(() => expect(drawn()).toEqual(['yellow']))
    click(HARBOUR)
    press('ArrowRight')
    press('ArrowLeft')
    expect(announced()).toHaveTextContent('Page 4 of 12')
    expect(screen.queryByRole('toolbar')).toBeNull()
  })
})

describe('highlights in the lists', () => {
  it('stand among the bookmarks with their passage, their color and their note', async () => {
    reader.marks = [aBookmark(4, 'The crossword'), aHighlight(4, { color: 'green', note: 'For Ove' }), aBookmark(9)]
    await openWords()
    press('o')
    await userEvent.click(screen.getByRole('tab', { name: 'Bookmarks' }))
    const list = within(await screen.findByRole('list', { name: 'Bookmarks' }))
    expect(list.getAllByRole('button', { name: /page 4|Page/i }).map(entry => entry.getAttribute('aria-label') ?? entry.textContent))
      .toEqual([
        'Page 4The crossword',
        'Actions for the bookmark of page 4',
        'Green highlight, page 4, The harbour library, For Ove',
        'Actions for the highlight on page 4',
        'Page 9',
        'Actions for the bookmark of page 9',
      ])

    await userEvent.click(list.getByRole('button', { name: 'Actions for the highlight on page 4' }))
    await userEvent.click(screen.getByRole('menuitem', { name: 'Edit the note' }))
    const field = await screen.findByRole('textbox', { name: 'Note' })
    expect(field).toHaveValue('For Ove')
    await userEvent.clear(field)
    await userEvent.click(screen.getByRole('button', { name: 'Save' }))
    expect(await screen.findByText('The note was removed')).toBeVisible()
    expect(reader.marks).toMatchObject([{ note: 'The crossword' }, { color: 'green', note: '' }, { page: 9 }])
  })
})

describe('the finds of a search', () => {
  const found = (page: number) => document.querySelectorAll(`[data-page="${page}"] [data-find]`)

  it('are marked on the page that a result opens, told as a number, and stay after a turn', async () => {
    await openWords({}, '?page=4&q=harbour')
    await waitFor(() => expect(found(4)).toHaveLength(1))
    expect(screen.getByText('1 find on page 4')).toBeInTheDocument()

    press('ArrowRight')
    await waitFor(() => expect(found(5)).toHaveLength(1))
    expect(screen.getByLabelText('Address')).toHaveTextContent('?q=harbour')
    press('o')
    await userEvent.click(screen.getByRole('tab', { name: 'Search' }))
    expect(screen.getByRole('textbox', { name: 'Words on the pages' })).toHaveValue('harbour')
  })

  it('end with the words in the field, and the words of the page stay for a selection', async () => {
    await openWords({}, '?page=4&q=harbour')
    await waitFor(() => expect(found(4)).toHaveLength(1))
    await userEvent.click(screen.getByRole('button', { name: 'Search this issue' }))
    await userEvent.clear(screen.getByRole('textbox', { name: 'Words on the pages' }))
    await waitFor(() => expect(found(4)).toHaveLength(0))
    drag(THE, HARBOUR)
    expect(selected()).toHaveLength(1)
  })

  it('stay on a phone, where the panel gives way to the chosen page', async () => {
    vi.stubGlobal('matchMedia', isCovered)
    reader.api.onGet('/api/reading/issues/issue-1/search').reply(200, {
      data: { total: 1, pages: [{ page: 9, line: [{ text: 'harbour', match: true }] }] },
    })
    await openWords()
    await userEvent.click(screen.getByRole('button', { name: 'Search this issue' }))
    await userEvent.keyboard('harbour{Enter}')
    await userEvent.click(await screen.findByRole('button', { name: /^Page 9/ }))
    await waitFor(() => expect(found(9)).toHaveLength(1))
  })
})
