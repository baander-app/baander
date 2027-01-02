import { act, fireEvent, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest'
import { aBookmark, aHighlight } from '../../__tests__/fixtures'
import {
  announced,
  ISSUE,
  ISSUE_PATH,
  NARROW,
  press,
  readerHarness,
  SAMPLE_WORDS,
  TEXT_PATH,
  WORDS_PATH,
} from '../../__tests__/reader-harness'
import { startLiveClient } from '../../../../../tests/live-updates/live-client'
import userEvent, { reachBars } from './moving-hand'

const reader = readerHarness()
const { openIssue } = reader

/** One page of 600 by 800 px that fills the stage, with "The harbour libra-" at 400 px and "ry opens again" at 480 px. */
const PAGE_4 = { reading: { page: 4, readAt: null, updatedAt: null } }
const THE = [100, 420]
const HARBOUR = [220, 420]
const OPENS = [220, 500]
const BESIDE = [30, 200]
const NOTHING = 'No words on this page can be selected so far.'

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

describe('reading a page as text', () => {
  const switchText = async () => {
    await userEvent.click(screen.getByRole('button', { name: 'View' }))
    await userEvent.click(screen.getByRole('switch', { name: 'Read as text' }))
    await userEvent.keyboard('{Escape}')
  }
  const text = () => document.querySelector<HTMLElement>('[data-page-text]')!

  it('shows its paragraphs with divided words closed, and turns to the next page with words', async () => {
    reader.words.set(5, [])
    reader.words.set(6, SAMPLE_WORDS.map((word, index) => (
      { ...word, text: index === 3 ? 'Rye' : word.text, block: index < 3 ? 0 : 1, continues: false }
    )))
    await openWords()
    await switchText()
    await waitFor(() => expect(text()).toHaveTextContent('Page 4The harbour library opens again'))
    expect(text().querySelectorAll('p')).toHaveLength(1)

    press('ArrowRight')
    // Page 5 is an advertisement.
    await waitFor(() => expect(text()).toHaveTextContent('Page 6The harbour libra'))
    expect([...text().querySelectorAll('p')].map(({ textContent }) => textContent)).toEqual(['The harbour libra', 'Rye opens again'])
    expect(announced()).toHaveTextContent('Page 6 of 12')
    await userEvent.click(screen.getByRole('button', { name: 'Previous page' }))
    await waitFor(() => expect(text()).toHaveTextContent('Page 4'))

    await switchText()
    expect(text()).toBeNull()
  })

  it('has the text size of the books in the panel View and on the keys, in the place of the size of the page', async () => {
    await openWords()
    await switchText()
    const size = () => text().querySelector('article')!.style.fontSize
    expect(size()).toBe('18px')
    press('+')
    expect(size()).toBe('19.8px')
    press('-')
    press('-')
    expect(size()).toBe('16.2px')
    press('0')
    expect(size()).toBe('18px')

    await userEvent.click(screen.getByRole('button', { name: 'View' }))
    expect(screen.queryByRole('radiogroup', { name: /^Size/ })).toBeNull()
    await userEvent.click(within(screen.getByRole('group', { name: /^Text size, 100\s%$/ })).getByRole('button', { name: 'Larger' }))
    expect(size()).toBe('19.8px')
    expect(screen.getByRole('group', { name: /^Text size, 110\s%$/ })).toBeVisible()
    await userEvent.click(screen.getByRole('switch', { name: 'Read as text' }))
    // The page behind the text is as large as it was.
    expect(screen.getByRole('radiogroup', { name: 'Size' })).toBeVisible()
  })

  it('leads back to the page with Escape, and from an enlarged one to the fitted page, before it leaves the issue', async () => {
    await openWords()
    press('+')
    await switchText()
    expect(text()).not.toBeNull()
    const width = () => parseFloat(document.querySelector<HTMLElement>('[data-page="4"]')!.parentElement!.style.width)
    expect(width()).toBe(750)
    act(() => screen.getByRole('button', { name: 'Next page' }).focus())
    press('Escape')
    expect(text()).toBeNull()
    expect(pages()).toHaveFocus()
    expect(width()).toBe(750)
    press('Escape')
    expect(width()).toBe(600)
    expect(pages()).toBeInTheDocument()
    press('Escape')
    expect(await screen.findByText('Reading home')).toBeInTheDocument()
  })

  it('turns at once for a tap at the edge and for a swipe, and brings the bars for a tap in the middle', async () => {
    await openWords()
    await switchText()
    const touch = (kind: 'pointerDown' | 'pointerMove' | 'pointerUp', clientX: number, clientY: number) => (
      fireEvent[kind](text(), { clientX, clientY, pointerType: 'touch', pointerId: 1, isPrimary: true, button: 0 })
    )
    const tap = (x: number) => {
      touch('pointerDown', x, 400)
      touch('pointerUp', x, 400)
      fireEvent.click(text(), { clientX: x, clientY: 400 })
    }
    const isRested = () => pages().hasAttribute('data-rested')
    reachBars()
    expect(isRested()).toBe(false)
    tap(580)
    expect(announced()).toHaveTextContent('Page 5 of 12')
    expect(isRested()).toBe(false)
    tap(20)
    expect(announced()).toHaveTextContent('Page 4 of 12')
    tap(300)
    expect(announced()).toHaveTextContent('Page 4 of 12')
    expect(isRested()).toBe(true)

    touch('pointerDown', 400, 400)
    touch('pointerMove', 380, 402)
    touch('pointerMove', 200, 404)
    expect(text().querySelector('article')!.style.transform).toBe('translateX(-200px)')
    touch('pointerUp', 200, 404)
    expect(announced()).toHaveTextContent('Page 5 of 12')
    // The browser scrolls with a finger that goes up or down first.
    touch('pointerDown', 400, 400)
    touch('pointerMove', 398, 300)
    touch('pointerMove', 200, 300)
    touch('pointerUp', 200, 300)
    expect(announced()).toHaveTextContent('Page 5 of 12')
  })

  it('names no language, which the server does not tell, neither in the text nor behind the picture', async () => {
    await openWords()
    expect((await screen.findByText('Words of page 4')).closest('[lang]')).toHaveAttribute('lang', '')
    await switchText()
    expect(text().querySelector('article')).toHaveAttribute('lang', '')
  })

  it('marks the finds of a search in the text', async () => {
    await openWords({}, '?q=harbour')
    await switchText()
    await waitFor(() => expect([...text().querySelectorAll('mark')].map(({ textContent }) => textContent)).toEqual(['harbour']))
  })

  it('says so on a page without words that was opened, and is no choice without any words', async () => {
    reader.words.set(4, [])
    await openWords()
    await switchText()
    expect(await screen.findByText('This page has no words.')).toBeInTheDocument()
    expect(announced()).toHaveTextContent('Page 4 of 12')
  })

  it('stays on a page without words that a jump led to, since a turn would call the next one read', async () => {
    reader.words.set(11, [])
    await openWords()
    await switchText()
    await userEvent.clear(screen.getByRole('textbox', { name: 'Page number' }))
    await userEvent.type(screen.getByRole('textbox', { name: 'Page number' }), '11{Enter}')
    expect(await screen.findByText('This page has no words.')).toBeInTheDocument()
    await act(async () => { await Promise.resolve() })
    expect(announced()).toHaveTextContent('Page 11 of 12')
  })

  it('ends a selection, whose bar belongs to the page', async () => {
    await openWords()
    drag(OPENS, HARBOUR)
    expect(screen.getByRole('toolbar', { name: 'Selected words' })).toBeVisible()
    await switchText()
    expect(screen.queryByRole('toolbar', { name: 'Selected words' })).toBeNull()
  })

  it('is not offered for a comic', async () => {
    await openIssue({ kind: 'comic' })
    await userEvent.click(screen.getByRole('button', { name: 'View' }))
    expect(screen.getByRole('radio', { name: 'One page' })).toBeVisible()
    expect(screen.queryByRole('switch', { name: 'Read as text' })).toBeNull()
  })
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

  it.each([
    ['words where there is room', 600, ['Copy', 'Search', 'Note']],
    ['icons on a phone', 390, ['', '', '']],
  ])('has a bar with %s, under the same names', async (_, width, shown) => {
    reader.stage = { width, height: 800 }
    await openWords()
    // The words stand at the same shares of the page, which is as wide as the stage.
    drag([width * 0.15, width * 0.7 + (800 - width * 4 / 3) / 2], [width * 0.4, width * 0.7 + (800 - width * 4 / 3) / 2])
    const names = ['Copy', 'Search this issue', 'Note']
    expect(names.map(name => bar().getByRole('button', { name }).textContent)).toEqual(shown)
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

  it('fits the column with a double click and selects no word, and leads back with the next one', async () => {
    await openWords()
    const width = () => parseFloat(document.querySelector<HTMLElement>('[data-page="4"]')!.parentElement!.style.width)
    const double = (at: number[]) => {
      click(at)
      click(at)
    }
    // The lines are 340 px wide, and have 92 % of 600 px then.
    double(HARBOUR)
    expect(selected()).toHaveLength(0)
    expect(width()).toBeCloseTo(600 * 600 * 0.92 / 340, 0)
    double(HARBOUR)
    expect(width()).toBe(600)
    // Beside the words, as on a photo, it goes to 250 %.
    double(BESIDE)
    expect(width()).toBe(1500)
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

  it('says that a page has no words when it is tried, and not while the page is read', async () => {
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
    await waitFor(() => expect(bar().getByRole('button', { name: 'Search this issue' })).toHaveFocus())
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

  it('says that a page has no words when it is asked', async () => {
    reader.words.set(4, [])
    await openWords()
    expect(screen.queryByText(NOTHING)).toBeNull()
    await waitFor(() => {
      press('Enter')
      expect(screen.getByText(NOTHING)).toBeVisible()
    })
  })
})

describe('words that the server recognizes while the issue is open', () => {
  const cursor = () => document.querySelector('[data-word-cursor]')
  const asked = (path: RegExp, page: number) => reader.api.history.get
    .filter(({ url }) => path.exec(url ?? '')?.[1] === String(page))
    .length
  /** How often the words and the text of page 4 were asked for. */
  const askedForPage4 = () => [asked(WORDS_PATH, 4), asked(TEXT_PATH, 4)]
  const answered = () => act(async () => { await new Promise(resolve => { setTimeout(resolve, 20) }) })

  /** Page 4 is only a picture, which the server has not read. */
  function holdBack() {
    reader.words.set(4, [])
    reader.api.onGet(TEXT_PATH).reply(({ url }) => {
      const page = Number(TEXT_PATH.exec(url!)![1])
      const text = reader.words.get(page)?.length === 0 ? '' : `Words of page ${page}`

      return [200, { data: { page, text } }]
    })
  }

  async function openEmptyPage(changes: Parameters<typeof openIssue>[0] = {}, search = '') {
    holdBack()
    await openWords(changes, search)
    await answered()
    expect(askedForPage4()).toEqual([1, 1])
  }

  it('make an issue without any searchable, and nothing else of it moves', async () => {
    const live = startLiveClient(['catalog', 'activity'])
    onTestFinished(live.release)
    reader.client.dispose()
    reader.client = live.client
    await openIssue({ ...PAGE_4, hasText: false })
    await screen.findByRole('img', { name: 'Page 4' })
    press('+')
    await userEvent.click(screen.getByRole('button', { name: 'Search this issue' }))
    const sheet = () => document.querySelector<HTMLElement>('[data-page="4"]')!.parentElement!.style
    const { width, transform } = sheet()
    expect(Number.parseFloat(width)).toBeGreaterThan(600)
    expect(screen.queryByRole('textbox', { name: 'Words on the pages' })).toBeNull()
    expect(askedForPage4()).toEqual([0, 0])

    // Another device has turned to page 9 since, which must not turn this one.
    reader.api.onGet(ISSUE_PATH).reply(200, {
      data: { ...ISSUE, hasText: true, reading: { page: 9, readAt: null, updatedAt: null } },
    })
    act(() => live.coordinator.hint(['catalog']))

    expect(await screen.findByRole('textbox', { name: 'Words on the pages' }, { timeout: 3000 })).toBeVisible()
    expect(await screen.findByText('Words of page 4')).toBeInTheDocument()
    expect(askedForPage4()).toEqual([1, 1])
    expect(announced()).toHaveTextContent('Page 4 of 12')
    expect([sheet().width, sheet().transform]).toEqual([width, transform])
    expect(screen.getByRole('tab', { name: 'Search' })).toHaveAttribute('aria-selected', 'true')

    const reads = () => reader.api.history.get.filter(({ url }) => url === ISSUE_PATH).length
    const before = reads()
    act(() => live.coordinator.hint(['catalog']))
    await act(async () => { await new Promise(resolve => { setTimeout(resolve, 800) }) })
    expect(reads()).toBe(before)
  })

  it('are asked for again when their page is shown again, and those of a page that has some are not', async () => {
    await openEmptyPage()
    press('ArrowRight')
    await waitFor(() => expect([asked(WORDS_PATH, 5), asked(TEXT_PATH, 5)]).toEqual([1, 1]))
    reader.words.delete(4)
    press('ArrowLeft')
    expect(await screen.findByText('Words of page 4')).toBeInTheDocument()
    await answered()
    drag(THE, HARBOUR)
    expect(selected()).toHaveLength(1)

    press('Escape')
    press('ArrowRight')
    press('ArrowLeft')
    await answered()
    expect(askedForPage4()).toEqual([2, 2])
    expect([asked(WORDS_PATH, 5), asked(TEXT_PATH, 5)]).toEqual([1, 1])
  })

  it('are asked for again by Enter, which finds them the next time', async () => {
    await openEmptyPage()
    reader.words.delete(4)
    press('Enter')
    expect(await screen.findByText(NOTHING)).toBeVisible()
    expect(await screen.findByText('Words of page 4')).toBeInTheDocument()
    await answered()
    press('Enter')
    expect(cursor()).not.toBeNull()
    expect(askedForPage4()).toEqual([2, 2])
  })

  it('are asked for again by a finger that rests on the page, once for each try', async () => {
    await openEmptyPage()
    for (const tries of [1, 2]) {
      point('pointerDown', THE, 'touch')
      expect(await screen.findByText(NOTHING)).toBeVisible()
      await waitFor(() => expect(askedForPage4()).toEqual([1 + tries, 1 + tries]))
      point('pointerUp', THE, 'touch')
      await answered()
      expect(askedForPage4()).toEqual([1 + tries, 1 + tries])
      expect(selected()).toHaveLength(0)
    }
  })

  it('are asked for again by a mouse that drags, without a word about it', async () => {
    await openEmptyPage()
    reader.words.delete(4)
    drag(THE, HARBOUR)
    expect(await screen.findByText('Words of page 4')).toBeInTheDocument()
    expect(askedForPage4()).toEqual([2, 2])
    expect(screen.queryByText(NOTHING)).toBeNull()
    await answered()
    drag(THE, HARBOUR)
    expect(selected()).toHaveLength(1)
  })

  it('are not asked for by themselves', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    onTestFinished(() => { vi.useRealTimers() })
    await openEmptyPage()
    await act(() => vi.advanceTimersByTimeAsync(10 * 60_000))
    act(() => {
      window.dispatchEvent(new Event('visibilitychange'))
      window.dispatchEvent(new Event('offline'))
      window.dispatchEvent(new Event('online'))
    })
    await act(() => vi.advanceTimersByTimeAsync(1000))
    expect(askedForPage4()).toEqual([1, 1])
  })

  it('get the finds of a search that is made again', async () => {
    reader.api.onGet(`${ISSUE_PATH}/search`).reply(200, { data: { total: 0, pages: [] } })
    await openEmptyPage({}, '?page=4&q=harbour')
    await userEvent.click(screen.getByRole('button', { name: 'Search this issue' }))
    reader.words.delete(4)
    await userEvent.keyboard('{Enter}')

    expect(await screen.findByText('1 find on page 4')).toBeInTheDocument()
    expect(asked(WORDS_PATH, 4)).toBe(2)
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
    reachBars()
    click(HARBOUR, 'touch')
    expect(pages()).not.toHaveAttribute('data-rested')
    const opened = bar('Yellow highlight')
    expect(opened.getByRole('button', { name: 'Yellow highlight' })).toHaveAttribute('aria-pressed', 'true')
    expect(opened.getByRole('button', { name: 'Pink highlight' })).toHaveAttribute('aria-pressed', 'false')
    expect(opened.getByText('For Ghita')).toBeVisible()
    expect(opened.getByRole('button', { name: 'Edit the note' })).toBeEnabled()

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
    await waitFor(() => expect(bar().getByRole('button', { name: 'Note' })).toHaveFocus())
    expect(reader.api.history.post).toEqual([])
    expect(drawn()).toEqual([])

    await userEvent.click(bar().getByRole('button', { name: 'Note' }))
    const field = await screen.findByRole('textbox', { name: 'Note' })
    expect(field).toHaveValue('For Ove')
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
    reader.stage = NARROW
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
