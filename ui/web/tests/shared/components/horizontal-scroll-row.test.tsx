import { act, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { HorizontalScrollRow } from '@/shared/components/horizontal-scroll-row'

const WIDTH = 1000
const scrollBy = vi.fn()
const resized = new Set<() => void>()

/** Tells the size as it begins to observe, as a browser does, and again with `resize`. */
class SizeTeller {
  private readonly tell: () => void

  constructor(tell: () => void) {
    this.tell = tell
  }

  observe() {
    resized.add(this.tell)
    this.tell()
  }

  disconnect() {
    resized.delete(this.tell)
  }
}

function reduceMotion(isReduced: boolean) {
  vi.stubGlobal('matchMedia', (query: string) => ({
    matches: isReduced && query === '(prefers-reduced-motion: reduce)',
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
  }))
}

function renderRow(contentWidth: number) {
  render(<HorizontalScrollRow role="list" aria-label="Albums"><button type="button">Low Tide</button></HorizontalScrollRow>)
  const row = screen.getByRole('list', { name: 'Albums' })
  const size = { clientWidth: WIDTH, scrollWidth: contentWidth }
  for (const name of ['clientWidth', 'scrollWidth'] as const) Object.defineProperty(row, name, { get: () => size[name] })
  Object.assign(row, { scrollBy })
  const scrollTo = (left: number) => {
    row.scrollLeft = left
    fireEvent.scroll(row)
  }
  const resize = (clientWidth: number) => act(() => {
    size.clientWidth = clientWidth
    resized.forEach(tell => tell())
  })

  const addEntries = (scrollWidth: number) => act(async () => {
    size.scrollWidth = scrollWidth
    row.append(document.createElement('button'))
  })

  return { frame: row.parentElement!, scrollTo, resize, addEntries }
}

const point = (element: Element, pointerType: string) => fireEvent.pointerEnter(element, { pointerType })
const arrows = () => [...document.querySelectorAll<HTMLElement>('[data-arrow]')].map(({ dataset }) => dataset.arrow)
const arrow = (side: string) => document.querySelector<HTMLElement>(`[data-arrow="${side}"]`)!

beforeEach(() => {
  reduceMotion(false)
  vi.stubGlobal('ResizeObserver', SizeTeller)
})
afterEach(() => {
  vi.unstubAllGlobals()
  scrollBy.mockClear()
})

it('keeps its entries in one line that scrolls', () => {
  renderRow(2500)
  expect(screen.getByRole('button', { name: 'Low Tide' })).toBeInTheDocument()
  expect(screen.getByRole('list', { name: 'Albums' })).toHaveStyle({ display: 'flex', overflowX: 'auto' })
})

it('has no arrow for a row that fits, and one on each side that hides something', () => {
  const { frame, scrollTo, resize } = renderRow(2500)
  expect(arrows()).toEqual([])
  point(frame, 'mouse')
  expect(arrows()).toEqual(['right'])
  scrollTo(700)
  expect(arrows()).toEqual(['left', 'right'])
  scrollTo(1500)
  expect(arrows()).toEqual(['left'])
  scrollTo(0)
  resize(2500)
  expect(arrows()).toEqual([])
  resize(600)
  expect(arrows()).toEqual(['right'])
  fireEvent.pointerLeave(frame)
  expect(arrows()).toEqual([])
})

it('gets its arrow when more entries come under a mouse that rests', async () => {
  const { frame, addEntries } = renderRow(WIDTH)
  point(frame, 'mouse')
  expect(arrows()).toEqual([])
  await addEntries(2500)
  expect(arrows()).toEqual(['right'])
})

it('has none for a finger', () => {
  const { frame } = renderRow(2500)
  point(frame, 'touch')
  expect(arrows()).toEqual([])
})

it.each([[false, 'smooth'], [true, 'instant']])('moves by 85 % of its width, with reduced motion %s: %s', (isReduced, behavior) => {
  reduceMotion(isReduced)
  const { frame, scrollTo } = renderRow(2500)
  point(frame, 'mouse')
  scrollTo(700)
  fireEvent.click(arrow('right'))
  expect(scrollBy).toHaveBeenLastCalledWith({ left: 850, behavior })
  fireEvent.click(arrow('left'))
  expect(scrollBy).toHaveBeenLastCalledWith({ left: -850, behavior })
})

it('keeps its arrows from the Tab key, from a screen reader and from the focus', () => {
  const { frame } = renderRow(2500)
  point(frame, 'mouse')
  expect(screen.getAllByRole('button').map(({ textContent }) => textContent)).toEqual(['Low Tide'])
  expect(arrow('right')).toHaveAttribute('tabindex', '-1')
  // Whoever prevents it keeps the focus where it is.
  expect(fireEvent.mouseDown(arrow('right'))).toBe(false)
})
