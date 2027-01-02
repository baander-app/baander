import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, render, screen, within } from '@testing-library/react'
import { KeyboardShortcutsHelp } from '../keyboard-shortcuts-help'
import { createShortcutDefinitions, type ShortcutDependencies } from '@/shared/lib/shortcut-definitions'
import { handsOf, type Read } from '@/features/reader/lib/gestures'
import { clearRegistry, registerShortcut, resetPlatformCache } from '@/shared/lib/shortcut-registry'

const KEY_SYMBOLS = /[←→↑↓⌘⇧↵⌫]/u

function renderHelp(platform: string, reads?: Read) {
  vi.spyOn(navigator, 'platform', 'get').mockReturnValue(platform)
  resetPlatformCache()
  render(<KeyboardShortcutsHelp open onOpenChange={() => {}} reader={reads && handsOf(reads)} />)

  return screen.getByRole('dialog')
}

function shortcutRow(description: string): HTMLElement {
  return screen.getByText(description).parentElement!
}

function registerShortcuts(dependencies: Partial<ShortcutDependencies> = {}) {
  for (const entry of createShortcutDefinitions(dependencies as ShortcutDependencies)) {
    registerShortcut(entry)
  }
}

describe('keyboard shortcuts help', () => {
  beforeEach(() => registerShortcuts())

  afterEach(() => {
    cleanup()
    clearRegistry()
    resetPlatformCache()
    vi.restoreAllMocks()
  })

  it('shows macOS modifier and arrow keys as icons rather than symbol characters', () => {
    const dialog = renderHelp('MacIntel')

    expect(dialog.textContent).not.toMatch(KEY_SYMBOLS)
    expect(within(shortcutRow('Next track')).getByRole('img', { name: 'Command' })).toBeInTheDocument()
    expect(within(shortcutRow('Next track')).getByRole('img', { name: 'Right arrow' })).toBeInTheDocument()
    expect(within(shortcutRow('Seek backward 10 seconds')).getByRole('img', { name: 'Shift' })).toBeInTheDocument()
    expect(within(shortcutRow('Seek backward 10 seconds')).getByRole('img', { name: 'Left arrow' })).toBeInTheDocument()
    expect(within(shortcutRow('Volume up')).getByRole('img', { name: 'Up arrow' })).toBeInTheDocument()
    expect(within(shortcutRow('Volume down')).getByRole('img', { name: 'Down arrow' })).toBeInTheDocument()
    expect(within(shortcutRow('Append to queue')).getByRole('img', { name: 'Return' })).toBeInTheDocument()
    expect(within(shortcutRow('Go back')).getByRole('img', { name: 'Delete' })).toBeInTheDocument()
    expect(within(shortcutRow('Open spotlight')).getByText('K')).toBeInTheDocument()
  })

  it('lists the shortcuts to the media types that are offered, each under its own number', () => {
    registerShortcuts({ offeredMedia: ['music', 'concerts'] })
    renderHelp('Linux x86_64')
    expect(within(shortcutRow('Concerts')).getByText('5')).toBeInTheDocument()
    expect(screen.queryByText('Reading')).toBeNull()
    expect(screen.queryByText('Audiobooks')).toBeNull()
    cleanup()

    registerShortcuts({ offeredMedia: ['music', 'audiobooks', 'concerts', 'ebooks'] })
    renderHelp('Linux x86_64')
    expect(within(shortcutRow('Concerts')).getByText('5')).toBeInTheDocument()
    expect(within(shortcutRow('Reading')).getByText('6')).toBeInTheDocument()
    expect(within(shortcutRow('Audiobooks')).getByText('7')).toBeInTheDocument()
  })

  it('names the keys of an open issue where Reading is offered', () => {
    registerShortcuts({ offeredMedia: ['music'] })
    renderHelp('Linux x86_64')
    expect(screen.queryByText('Open issue or book')).toBeNull()
    cleanup()

    registerShortcuts({ offeredMedia: ['music', 'ebooks'] })
    renderHelp('Linux x86_64')
    expect(screen.getByRole('heading', { name: 'Open issue or book' })).toBeInTheDocument()
    expect(within(shortcutRow('Bookmark the page, or remove its bookmark')).getByText('B')).toBeInTheDocument()
    expect(within(shortcutRow('Pages or contents, and bookmarks')).getByText('O')).toBeInTheDocument()
    expect(within(shortcutRow('Back to the page before a jump')).getByText('Backspace')).toBeInTheDocument()
    expect(within(shortcutRow('Larger text in a book, or zoom in on a page')).getByText('Plus')).toBeInTheDocument()
  })

  it('begins with the keys of reading over an open issue or book, and lists none that does something else there', () => {
    const keysOf = (description: string) => (
      within(shortcutRow(description)).queryAllByRole('img').map(icon => icon.getAttribute('aria-label')).join()
      || [...shortcutRow(description).querySelectorAll('kbd')].map(key => key.textContent).join()
    )
    const headings = () => screen.getAllByRole('heading', { level: 3 }).map(heading => heading.textContent)
    renderHelp('Linux x86_64')
    expect(headings()[0]).toBe('Transport')
    expect(screen.getByText('Play / Pause')).toBeInTheDocument()
    cleanup()

    renderHelp('Linux x86_64', 'magazine')
    expect(headings()).toEqual(['Reading', 'With the mouse', 'Transport', 'Navigation', 'Search', 'Media type', 'Queue & panel'])
    expect(keysOf('Turn the page, or move on an enlarged one')).toBe('Left arrow,Right arrow')
    expect(keysOf('Go on to the next page')).toBe('Space')
    expect(keysOf('Go back or on by a page')).toBe('Page Up,Page Down')
    expect(keysOf('First or last page')).toBe('Home,End')
    expect(keysOf('Close what is open, then leave the issue or book')).toBe('Esc')
    expect(keysOf('Search the words of the issue or book')).toBe('Ctrl,F')
    expect(keysOf('Next find')).toBe('F3')
    expect(keysOf('Previous find')).toBe('Shift,F3')
    expect(keysOf('Select more words, after Enter')).toBe('Left arrow,Right arrow')
    expect(shortcutRow('Zoom in or out')).toHaveTextContent('CtrlWheel')
    expect(shortcutRow('Select words')).toHaveTextContent('Drag over them')
    const others = ['Play / Pause', 'Seek forward 10 seconds', 'Volume up', 'Go back', 'Fullscreen lyrics', 'Open / Play selected item', 'Grid view']
    for (const other of others) expect(screen.queryByText(other)).toBeNull()
    expect(screen.getByText('Next track')).toBeInTheDocument()
  })

  it.each(['comic', 'pictureBook'] as const)('leaves out over a %s what needs words, for the keys and for the mouse', reads => {
    renderHelp('Linux x86_64', reads)
    expect(shortcutRow('Zoom in or out')).toBeVisible()
    expect(shortcutRow('Go on to the next page')).toBeVisible()
    const withWords = ['Select words on the page', 'Select more words, after Enter', 'Select words', 'Next find', 'Previous find', 'Search the words of the issue or book']
    for (const other of withWords) expect(screen.queryByText(other)).toBeNull()
  })

  it('names modifiers in words on other platforms and keeps arrow keys as icons', () => {
    const dialog = renderHelp('Linux x86_64')

    expect(dialog.textContent).not.toMatch(KEY_SYMBOLS)
    expect(within(shortcutRow('Next track')).getByText('Ctrl')).toBeInTheDocument()
    expect(within(shortcutRow('Next track')).getByRole('img', { name: 'Right arrow' })).toBeInTheDocument()
    expect(within(shortcutRow('Volume up (large)')).getByText('Shift')).toBeInTheDocument()
    expect(within(shortcutRow('Append to queue')).getByText('Enter')).toBeInTheDocument()
    expect(within(shortcutRow('Go back')).getByText('Backspace')).toBeInTheDocument()
  })
})
