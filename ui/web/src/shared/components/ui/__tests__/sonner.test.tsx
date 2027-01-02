import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { toast } from 'sonner'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { noticesGone } from '../../../../../tests/notices'
import { Toaster } from '../sonner'

afterEach(async () => {
  await noticesGone()
  cleanup()
})

it('writes the explanation of a toast in the colour and font of the theme', async () => {
  render(<Toaster />)
  toast.error('Playback request failed', { description: 'The other device does not answer.' })

  const explanation = getComputedStyle(await screen.findByText('The other device does not answer.'))
  expect(explanation.color).toBe('var(--color-muted-foreground)')
  expect(explanation.fontFamily).toBe('var(--font-ui)')
})

describe('the focus and the notices', () => {
  beforeEach(() => {
    render(
      <>
        <a href="/reading/issues/one">The issue</a>
        <input aria-label="Notes" />
        <Toaster />
      </>,
    )
  })

  const pressUndo = async () => {
    screen.getByRole('link', { name: 'The issue' }).focus()
    act(() => { toast('The bookmark was removed', { action: { label: 'Undo', onClick: vi.fn() } }) })
    // jsdom has no pointer capture, which Sonner takes for a press.
    const undo = await screen.findByRole('button', { name: 'Undo' })
    undo.focus()
    fireEvent.click(undo)
  }
  const allGone = () => waitFor(() => expect(screen.queryByText('The bookmark was removed')).toBeNull())

  it('stays in the field where somebody writes when the notice goes that they pressed before', async () => {
    await pressUndo()
    await userEvent.click(screen.getByRole('textbox', { name: 'Notes' }))
    expect(screen.getByRole('textbox', { name: 'Notes' })).toHaveFocus()
    await allGone()
    expect(screen.getByRole('textbox', { name: 'Notes' })).toHaveFocus()
  })

  it('goes back to where it was when nobody has gone on', async () => {
    await pressUndo()
    await allGone()
    await waitFor(() => expect(screen.getByRole('link', { name: 'The issue' })).toHaveFocus())
  })
})
