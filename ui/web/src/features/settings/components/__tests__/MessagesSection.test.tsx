import { cleanup, screen } from '@testing-library/react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { renderAt } from '../../../../../tests/pages'
import { MessagesSection } from '../MessagesSection'

vi.mock('@/features/notification/components/BrowserPushSetting', () => ({ BrowserPushSetting: () => <p>This browser</p> }))
vi.mock('@/features/notification/components/MessageKinds', () => ({ MessageKinds: () => <p>The kinds</p> }))

/** The observers that are at work, to report a new size of the settings to. */
let observers: Set<() => void>

beforeEach(() => {
  observers = new Set()
  vi.stubGlobal('ResizeObserver', class {
    private readonly report: () => void
    constructor(report: () => void) { this.report = report }
    observe() { observers.add(this.report); this.report() }
    disconnect() { observers.delete(this.report) }
  })
})

afterEach(() => {
  cleanup()
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

/** Renders the section in the settings, where its heading stands `top` pixels below the edge. */
function show(address: string, top: number) {
  renderAt(address, [{ path: '/settings', element: <div data-testid="scroller"><div><MessagesSection /></div></div> }])
  const heading = screen.getByRole('heading', { name: 'Notifications' })
  const scroller = screen.getByTestId('scroller')
  const place = { top }
  vi.spyOn(heading, 'getBoundingClientRect').mockImplementation(() => ({ top: place.top - scroller.scrollTop }) as DOMRect)
  return { heading, scroller, place }
}

const resize = () => observers.forEach(report => report())

it('is where the address leads, also when the settings above it load later', () => {
  const { heading, scroller, place } = show('/settings#notifications', 500)
  expect(heading).toHaveFocus()
  resize()
  expect(scroller.scrollTop).toBe(492)

  place.top = 900
  resize()
  expect(scroller.scrollTop).toBe(892)
})

it('stays under a pointer that presses a setting, and lets the member scroll away', () => {
  const { scroller, place } = show('/settings#notifications', 500)
  screen.getByText('The kinds').dispatchEvent(new Event('pointerdown', { bubbles: true }))
  place.top = 700
  resize()
  expect(scroller.scrollTop).toBe(692)

  window.dispatchEvent(new Event('wheel'))
  expect(observers.size).toBe(0)
})

it('leaves the settings alone without its name in the address', () => {
  const { heading } = show('/settings', 500)

  expect(heading).not.toHaveFocus()
  expect(observers.size).toBe(0)
})
