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
    observe() { observers.add(this.report) }
    disconnect() { observers.delete(this.report) }
  })
})

afterEach(() => {
  cleanup()
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

/** Renders the section in the settings, and tells how often its heading was brought into view. */
function show(address: string) {
  const scrollIntoView = vi.fn()
  // jsdom has no layout, so it has no such method to spy on.
  HTMLElement.prototype.scrollIntoView = scrollIntoView
  renderAt(address, [{ path: '/settings', element: <div><div><MessagesSection /></div></div> }])
  const heading = screen.getByRole('heading', { name: 'Notifications' })
  return { heading, scrollIntoView }
}

const resize = () => observers.forEach(report => report())

it('is where the address leads before anything has reported a size, and when the settings above it load later', () => {
  const { heading, scrollIntoView } = show('/settings#notifications')
  expect(heading).toHaveFocus()
  expect(scrollIntoView).toHaveBeenCalledExactlyOnceWith({ block: 'start' })
  expect(scrollIntoView.mock.contexts).toEqual([heading])

  resize()
  expect(scrollIntoView).toHaveBeenCalledTimes(2)
})

it('stays under a pointer that presses a setting, and lets the member scroll away', () => {
  const { scrollIntoView } = show('/settings#notifications')
  screen.getByText('The kinds').dispatchEvent(new Event('pointerdown', { bubbles: true }))
  resize()
  expect(scrollIntoView).toHaveBeenCalledTimes(2)

  window.dispatchEvent(new Event('wheel'))
  expect(observers.size).toBe(0)
})

it('leaves the settings alone without its name in the address', () => {
  const { heading, scrollIntoView } = show('/settings')

  expect(heading).not.toHaveFocus()
  expect(scrollIntoView).not.toHaveBeenCalled()
  expect(observers.size).toBe(0)
})
