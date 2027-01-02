import { act, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, it } from 'vitest'
import { MainArea } from '@/shared/components/page-layout'
import { useContextPanelStore } from '../../stores/context-panel-store'
import { SkipNavigation } from '../SkipNavigation'

function renderPage() {
  render(
    <>
      <SkipNavigation />
      <nav><a href="/music">Home</a></nav>
      <MainArea>
        <p>Ghita Nørby reads aloud.</p>
        <button type="button">Play</button>
      </MainArea>
    </>,
  )
}

const link = () => screen.queryByRole('link', { name: 'Skip to content' })
const main = () => screen.getByRole('main')

async function skip() {
  await userEvent.tab()
  expect(link()).toHaveFocus()
  await userEvent.keyboard('{Enter}')
  expect(main()).toHaveFocus()
}

afterEach(() => act(() => useContextPanelStore.setState(useContextPanelStore.getInitialState())))

it('is the first stop of the Tab key, and leads to the content, whose first control follows', async () => {
  const address = window.location.href
  renderPage()
  await skip()
  expect(window.location.href).toBe(address)
  await userEvent.tab()
  expect(screen.getByRole('button', { name: 'Play' })).toHaveFocus()
  // A press on the words would bring the focus to a main area that can take it.
  expect(main()).not.toHaveAttribute('tabindex')
  await userEvent.click(screen.getByText('Ghita Nørby reads aloud.'))
  expect(document.body).toHaveFocus()
})

it('takes the focus from the content with a press there', async () => {
  renderPage()
  await skip()
  await userEvent.click(screen.getByText('Ghita Nørby reads aloud.'))
  expect(document.body).toHaveFocus()
  expect(main()).not.toHaveAttribute('tabindex')
})

it('leaves the focus on the content while another window has it', async () => {
  renderPage()
  await skip()
  // The browser tells the element that has the focus, which stays the active one.
  main().dispatchEvent(new FocusEvent('blur'))
  expect(main()).toHaveFocus()
  expect(main()).toHaveAttribute('tabindex', '-1')
})

it('is away while an open issue or book covers the navigation', () => {
  renderPage()
  expect(link()).toBeInTheDocument()
  act(() => useContextPanelStore.getState().setIsCovered(true))
  expect(link()).toBeNull()
  act(() => useContextPanelStore.getState().setIsCovered(false))
  expect(link()).toBeInTheDocument()
})
