import { act, fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest'
import { startLiveClient } from '../../../../../tests/live-updates/live-client'
import { known } from '../../__tests__/fixtures'
import {
  announced,
  COMIC,
  ISSUE,
  ISSUE_PATH,
  PAGE_PATH,
  press,
  readerHarness,
  RIGHT_TO_LEFT,
  TEXT_PATH,
  WORDS_PATH,
} from '../../__tests__/reader-harness'
import type { IssueDetail } from '../../api/types'
import { useReaderViewStore } from '../../stores/reader-view-store'

const reader = readerHarness()
const { openIssue } = reader

const button = (name: string | RegExp) => screen.getByRole('button', { name })
const pages = () => screen.getByRole('region', { name: /Sample Weekly/ })
const panel = () => within(screen.getByRole('complementary'))
const at = (page: number) => ({ reading: { page, readAt: null, updatedAt: null } })
const isAtLeft = (control: HTMLElement) => control.style.left !== ''
const chevron = (control: HTMLElement) => control.querySelector('svg')?.classList.value ?? ''
const asked = (path: RegExp | string) => reader.api.history.get
  .filter(({ url }) => typeof path === 'string' ? url === path : path.test(url ?? ''))

interface Turned {
  name: string
  issue: Partial<IssueDetail>
  onwardKey: string
  backKey: string
  nextIsAtLeft: boolean
}

const DIRECTIONS: Turned[] = [
  { name: 'left to right', issue: {}, onwardKey: 'ArrowRight', backKey: 'ArrowLeft', nextIsAtLeft: false },
  { name: 'right to left', issue: RIGHT_TO_LEFT, onwardKey: 'ArrowLeft', backKey: 'ArrowRight', nextIsAtLeft: true },
]

describe.each(DIRECTIONS)('an issue that is read from $name', ({ issue, onwardKey, backKey, nextIsAtLeft }) => {
  it('keeps the names and the order of its pages for screen readers', async () => {
    await openIssue({ ...issue, ...at(2) })
    expect(announced()).toHaveTextContent('Pages 2 and 3 of 12')
    const sheet = (await screen.findByRole('img', { name: 'Page 3' })).closest<HTMLElement>('[data-page]')!.parentElement!
    expect(within(sheet).getAllByRole('img').map(picture => picture.getAttribute('alt'))).toEqual(['Page 2', 'Page 3'])
  })

  it('has the next pages ready at the side from which they come in', async () => {
    await openIssue({ ...issue, ...at(2) })
    const offset = (page: number) => {
      const { transform } = document.querySelector(`[data-page="${page}"]`)!.parentElement!.parentElement!.style

      return Number(/translateX\((-?[\d.]+)px/.exec(transform)![1])
    }
    expect(Math.sign(offset(4))).toBe(nextIsAtLeft ? -1 : 1)
    expect(offset(1)).toBe(-offset(4))
  })

  it('turns with the arrow and with the button at the side of the next page', async () => {
    await openIssue(issue)
    expect(isAtLeft(button('Next page'))).toBe(nextIsAtLeft)
    expect(isAtLeft(button('Previous page'))).toBe(!nextIsAtLeft)
    expect(chevron(button('Next page'))).toContain(nextIsAtLeft ? 'chevron-left' : 'chevron-right')
    expect(button('Previous page')).toBeDisabled()

    press(onwardKey)
    expect(announced()).toHaveTextContent('Pages 2 and 3 of 12')
    // It shows for a mouse that is near, which a page without a layout cannot tell.
    await userEvent.setup({ pointerEventsCheck: 0 }).click(button('Next page'))
    expect(announced()).toHaveTextContent('Pages 4 and 5 of 12')
    press(backKey)
    expect(announced()).toHaveTextContent('Pages 2 and 3 of 12')
  })

  it('has the slider and the overview go the same way', async () => {
    await openIssue({ ...issue, ...at(2) })
    const slider = screen.getByRole('slider', { name: 'Page' })
    act(() => slider.focus())
    fireEvent.keyDown(slider, { key: onwardKey })
    fireEvent.keyDown(slider, { key: onwardKey })
    expect(announced()).toHaveTextContent('Pages 4 and 5 of 12')

    act(() => pages().focus())
    press('o')
    const entry = (page: number) => panel().getByRole('button', { name: `Page ${page}` })
    expect(entry(4)).toHaveFocus()
    press(onwardKey)
    expect(entry(5)).toHaveFocus()
    press('Home')
    expect(entry(1)).toHaveFocus()
    press(onwardKey)
    expect(entry(2)).toHaveFocus()
    press(backKey)
    expect(entry(1)).toHaveFocus()
    press('End')
    expect(entry(12)).toHaveFocus()

    const place = (page: number) => Number(/translate\((-?[\d.]+)px/.exec(entry(page).closest('li')!.style.transform)![1])
    expect(place(1) > place(2)).toBe(nextIsAtLeft)
  })

  it('points to the next issue the way that the pages go', async () => {
    await openIssue({
      ...issue,
      previous: { publicId: 'issue-0', kind: 'magazine', designation: known({ week: 50, year: 2026 }) },
      next: { publicId: 'issue-2', kind: 'magazine', designation: known({ week: 52, year: 2026 }) },
    })
    expect(chevron(button('Previous issue Week 50, 2026'))).toContain(nextIsAtLeft ? 'chevron-right' : 'chevron-left')
    press('End')
    expect(chevron(button('Next issue Week 52, 2026'))).toContain(nextIsAtLeft ? 'chevron-left' : 'chevron-right')
  })
})

describe('the reading direction of a title', () => {
  const choices = () => within(screen.getByRole('radiogroup', { name: 'Reading direction of this title' }))
  const choose = async (name: string) => {
    await userEvent.click(button('View'))
    await userEvent.click(choices().getByRole('radio', { name }))
    await userEvent.keyboard('{Escape}')
  }

  it('is chosen in the panel View for this title alone, and the pages stand turned at once', async () => {
    await openIssue({ ...COMIC, ...at(2) })
    await choose('Right to left')
    expect(announced()).toHaveTextContent('Pages 2 and 3 of 12')
    expect(document.querySelector('[data-settles]')).toBeNull()
    expect(isAtLeft(button('Next page'))).toBe(true)
    act(() => pages().focus())
    press('ArrowLeft')
    expect(announced()).toHaveTextContent('Pages 4 and 5 of 12')
    expect(useReaderViewStore.getState().directions).toEqual({ '': { 'publication-1': 'rightToLeft' } })

    await choose('Left to right')
    expect(isAtLeft(button('Next page'))).toBe(false)
    expect(useReaderViewStore.getState().directions).toEqual({ '': {} })
  })

  it('is that of the next issue of the title too', async () => {
    const next = { publicId: 'issue-2', kind: 'comic', designation: known({ number: 13, year: 2019 }) } as const
    reader.api.onGet('/api/reading/issues/issue-2').reply(200, { data: { ...ISSUE, ...COMIC, ...RIGHT_TO_LEFT, ...next } })
    await openIssue({ ...COMIC, ...RIGHT_TO_LEFT, next })
    await choose('Left to right')
    act(() => pages().focus())
    press('End')
    await userEvent.click(button('Next issue No. 13, 2019'))

    expect(await screen.findByRole('region', { name: 'Sample Weekly, No. 13, 2019' })).toHaveFocus()
    expect(isAtLeft(button('Next page'))).toBe(false)
    press('ArrowRight')
    expect(announced()).toHaveTextContent('Pages 2 and 3 of 12')
    await userEvent.click(button('View'))
    expect(choices().getByRole('radio', { name: 'Left to right' })).toBeChecked()
  })

  it('can be taken back in a magazine from left to right that the member once turned', async () => {
    useReaderViewStore.getState().chooseDirection('', 'publication-1', 'rightToLeft')
    await openIssue()
    expect(isAtLeft(button('Next page'))).toBe(true)
    await choose('Left to right')

    expect(isAtLeft(button('Next page'))).toBe(false)
    expect(useReaderViewStore.getState().directions).toEqual({ '': {} })
    await userEvent.click(button('View'))
    expect(screen.queryByRole('radiogroup', { name: 'Reading direction of this title' })).toBeNull()
  })

  it('stands after Shift pairs, for comics and for what is read from right to left', async () => {
    await openIssue(RIGHT_TO_LEFT)
    await userEvent.click(button('View'))
    expect(choices().getByRole('radio', { name: 'Right to left' })).toBeChecked()
    const groups = screen.getAllByRole('radiogroup').map(group => document.getElementById(group.getAttribute('aria-labelledby')!)?.textContent)
    expect(groups).toEqual(['Pages', 'Reading direction of this title', 'Size', 'Paper'])
  })

  it('is no choice in a magazine that is read from left to right', async () => {
    await openIssue()
    await userEvent.click(button('View'))
    expect(screen.getByRole('switch', { name: 'Shift pairs' })).toBeVisible()
    expect(screen.queryByRole('radiogroup', { name: 'Reading direction of this title' })).toBeNull()
  })
})

describe('a comic', () => {
  /** One page fills the stage. */
  const stage = () => document.querySelector('[data-page="4"]')!.parentElement!.parentElement!.parentElement!
  const finger = (kind: 'pointerDown' | 'pointerMove' | 'pointerUp', clientX: number) => (
    fireEvent[kind](stage(), { clientX, clientY: 420, pointerType: 'touch', pointerId: 1, button: 0 })
  )

  beforeEach(() => { reader.stage = { width: 600, height: 800 } })

  it('is named by its number and its story, and by the number alone for screen readers', async () => {
    await openIssue(COMIC)
    expect(pages()).toHaveAccessibleName('Sample Weekly, No. 12, 2019')
    expect(screen.getByText('The Long Night').parentElement).toHaveTextContent('No. 12, 2019 · The Long Night')
  })

  // The kind decides, also when an answer should say that there are words.
  it.each([false, true])('has no search and asks for no words, with hasText %s', async hasText => {
    await openIssue({ ...COMIC, ...at(4), hasText }, '?q=harbour')
    await screen.findByRole('img', { name: 'Page 4' })
    expect(screen.queryByRole('button', { name: 'Search this issue' })).toBeNull()

    press('o')
    expect(panel().getAllByRole('tab').map(tab => tab.textContent)).toEqual(['Pages', 'Bookmarks'])
    expect(screen.getByRole('complementary')).toHaveAccessibleName('Pages and bookmarks')
    await userEvent.click(panel().getByRole('tab', { name: 'Bookmarks' }))
    expect(await panel().findByText('No bookmarks yet. While you read, press the ribbon in the upper bar or the key B.')).toBeVisible()
    expect([...asked(TEXT_PATH), ...asked(WORDS_PATH)]).toEqual([])
  })

  it('leaves Enter alone', async () => {
    await openIssue({ ...COMIC, ...at(4) })
    await screen.findByRole('img', { name: 'Page 4' })
    // An event that nobody prevented is the browser's.
    expect(press('Enter')).toBe(true)
    expect(screen.queryByText(/words/i)).toBeNull()
    press('ArrowRight')
    expect(announced()).toHaveTextContent('Page 5 of 12')
  })

  it('turns under a finger that rested on the page first', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    onTestFinished(() => { vi.useRealTimers() })
    await openIssue({ ...COMIC, ...at(4) })
    await screen.findByRole('img', { name: 'Page 4' })
    finger('pointerDown', 500)
    act(() => { vi.advanceTimersByTime(900) })
    finger('pointerMove', 300)
    finger('pointerMove', 280)
    finger('pointerUp', 280)
    expect(announced()).toHaveTextContent('Page 5 of 12')
    expect(screen.queryByText(/words/i)).toBeNull()
  })

  it('is not asked for again while it is open', async () => {
    const live = startLiveClient(['catalog', 'activity'])
    onTestFinished(live.release)
    reader.client.dispose()
    reader.client = live.client
    await openIssue(COMIC)
    await screen.findByRole('img', { name: 'Page 1' })
    const before = asked(ISSUE_PATH).length
    act(() => live.coordinator.hint(['catalog']))
    await act(() => new Promise(resolve => { setTimeout(resolve, 800) }))
    expect(before).toBe(1)
    expect(asked(ISSUE_PATH)).toHaveLength(1)
  })

  it('asks for a sharper picture only where the page is wider than the usual one', async () => {
    vi.stubGlobal('devicePixelRatio', 3)
    const sizes = [1200, 1600, 1601, 1500, 1500].map((width): [number, number] => [width, width * 4 / 3])
    reader.stage = { width: 1400, height: 1200 }
    await openIssue({ ...COMIC, ...at(2), pageCount: sizes.length, pageSizes: sizes })
    const sharp = () => asked(PAGE_PATH)
      .filter(({ params }) => (params as { width: number }).width === 2400)
      .map(({ url }) => Number(PAGE_PATH.exec(url!)![1]))
    await waitFor(() => expect(sharp()).toEqual([3]))
    press('ArrowRight')
    await waitFor(() => expect(asked(PAGE_PATH).some(({ url }) => url?.endsWith('/5'))).toBe(true))
    expect(sharp()).toEqual([3])
  })
})
