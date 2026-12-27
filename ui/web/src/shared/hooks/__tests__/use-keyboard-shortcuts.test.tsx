import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, useLocation } from 'react-router-dom'
import { afterEach, describe, expect, it } from 'vitest'
import { Dialog, DialogContent, DialogTitle } from '@/shared/components/ui/dialog'
import { useKeyboardShortcuts } from '../use-keyboard-shortcuts'

function Page({ dialog = false }: { dialog?: boolean }) {
  useKeyboardShortcuts()
  return (
    <>
      <output aria-label="Location">{useLocation().pathname}</output>
      <input aria-label="Search" />
      <Dialog open={dialog}>
        <DialogContent aria-describedby={undefined}>
          <DialogTitle>A film</DialogTitle>
        </DialogContent>
      </Dialog>
    </>
  )
}

function renderPage(dialog = false) {
  render(<MemoryRouter initialEntries={['/music']}><Page dialog={dialog} /></MemoryRouter>)
  return userEvent.setup()
}

const location = () => screen.getByRole('status', { name: 'Location', hidden: true }).textContent

afterEach(cleanup)

describe('the shortcut for settings', () => {
  it.each(['Control', 'Meta'])('opens settings with %s and comma', async (modifier) => {
    const user = renderPage()

    await user.keyboard(`{${modifier}>},{/${modifier}}`)

    expect(location()).toBe('/settings')
  })

  it('does nothing without the modifier, or while a text field has the focus', async () => {
    const user = renderPage()

    await user.keyboard(',')
    expect(location()).toBe('/music')

    await user.click(screen.getByRole('textbox', { name: 'Search' }))
    await user.keyboard('{Control>},{/Control}')
    expect(location()).toBe('/music')
  })

  it('does nothing while a dialog is open', async () => {
    const user = renderPage(true)

    await user.keyboard('{Control>},{/Control}')

    expect(location()).toBe('/music')
  })

  it('ignores a held key, and leaves one entry in the history however often it is pressed', async () => {
    const user = renderPage()
    fireEvent.keyDown(document.body, { key: ',', ctrlKey: true, repeat: true })
    expect(location()).toBe('/music')

    await user.keyboard('{Control>},,,{/Control}')
    expect(location()).toBe('/settings')

    await user.keyboard('{Backspace}')
    expect(location()).toBe('/music')
  })
})
