import { useState } from 'react'
import { act, cleanup, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, describe, expect, it } from 'vitest'
import { Dialog, DialogContent, DialogTitle } from '@/shared/components/ui/dialog'
import { Sheet, SheetContent, SheetTitle } from '@/shared/components/ui/sheet'
import { render } from '../../../../tests/test-utils'

const FORMS = {
  dialog: [Dialog, DialogContent, DialogTitle],
  sheet: [Sheet, SheetContent, SheetTitle],
} as const

interface PageProps {
  form: keyof typeof FORMS
  onCloseAutoFocus?: (event: Event) => void
}

function Page({ form, onCloseAutoFocus }: PageProps) {
  const [open, setOpen] = useState(false)
  const [Root, Content, Title] = FORMS[form]

  return (
    <>
      <div role="group" aria-label="Pages" tabIndex={0} onKeyDown={({ key }) => { if (key === '?') setOpen(true) }} />
      <button>Beside</button>
      <Root open={open} onOpenChange={setOpen}>
        <Content aria-describedby={undefined} {...(onCloseAutoFocus && { onCloseAutoFocus })}>
          <Title>Help</Title>
        </Content>
      </Root>
    </>
  )
}

async function openAndClose(props: PageProps) {
  const user = userEvent.setup()
  render(<Page {...props} />)
  act(() => screen.getByRole('group').focus())
  await user.keyboard('?')
  await screen.findByRole('dialog')
  expect(screen.getByRole('group', { hidden: true })).not.toHaveFocus()
  await user.keyboard('{Escape}')
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull())
}

afterEach(cleanup)

describe('a window that a key opened', () => {
  it.each(['dialog', 'sheet'] as const)('gives the focus back to what had it: a %s', async (form) => {
    await openAndClose({ form })

    await waitFor(() => expect(screen.getByRole('group')).toHaveFocus())
  })

  it('leaves the focus to its owner, who may know a better place', async () => {
    await openAndClose({
      form: 'dialog',
      onCloseAutoFocus: event => {
        event.preventDefault()
        screen.getByRole('button', { name: 'Beside' }).focus()
      },
    })

    await waitFor(() => expect(screen.getByRole('button', { name: 'Beside' })).toHaveFocus())
  })
})
