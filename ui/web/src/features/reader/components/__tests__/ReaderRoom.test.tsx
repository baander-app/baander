import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { render } from '../../../../../tests/test-utils'
import { COVERS_APP } from '../../lib/thresholds'
import { ReaderRoom } from '../ReaderRoom'

const isCovered = () => useContextPanelStore.getState().isCovered

/** A window that is as small as a phone, or larger. */
function openWindow(isSmall: boolean) {
  vi.stubGlobal('matchMedia', (query: string) => ({
    matches: isSmall && query === COVERS_APP,
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
  }))

  return render(
    <ReaderRoom>
      {({ full, onSwitchFull }) => onSwitchFull && (
        <button type="button" onClick={() => onSwitchFull(!full)}>{full ? 'Leave full screen' : 'Full screen'}</button>
      )}
    </ReaderRoom>,
  )
}

afterEach(() => {
  vi.unstubAllGlobals()
  Reflect.deleteProperty(document.documentElement, 'requestFullscreen')
  useContextPanelStore.setState(useContextPanelStore.getInitialState())
})

describe('the room of the reader', () => {
  it('covers the application in a small window, and gives it back', () => {
    const { unmount } = openWindow(true)
    expect(isCovered()).toBe(true)
    unmount()
    expect(isCovered()).toBe(false)
  })

  it('covers the application in a larger window only in full screen', async () => {
    openWindow(false)
    expect(isCovered()).toBe(false)
    await userEvent.click(screen.getByRole('button', { name: 'Full screen' }))
    expect(isCovered()).toBe(true)
    await userEvent.click(screen.getByRole('button', { name: 'Leave full screen' }))
    expect(isCovered()).toBe(false)
  })

  it('offers full screen in a small window only where the browser has it', () => {
    const { unmount } = openWindow(true)
    expect(screen.queryByRole('button')).toBeNull()
    unmount()

    document.documentElement.requestFullscreen = () => Promise.resolve()
    openWindow(true)
    expect(screen.getByRole('button', { name: 'Full screen' })).toBeInTheDocument()
  })
})
