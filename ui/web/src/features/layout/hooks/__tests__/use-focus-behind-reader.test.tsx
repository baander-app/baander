import { useSyncExternalStore } from 'react'
import { act, cleanup, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { BrowserRouter, Link, Route, Routes, useNavigate } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { useFocusBehindReader } from '../use-focus-behind-reader'

const ISSUE = '/reading/issues/spring'

/** What the list shows, and whether the server has answered with it. */
let cards: readonly ('cover' | 'name' | 'continue')[]
let page = 8
let isListThere = true
const answer = new EventTarget()

function onAnswer(listener: () => void) {
  answer.addEventListener('list', listener)

  return () => answer.removeEventListener('list', listener)
}

function showList() {
  isListThere = true
  answer.dispatchEvent(new Event('list'))
}

function Titles() {
  const navigate = useNavigate()
  const isThere = useSyncExternalStore(onAnswer, () => isListThere)

  return (
    <>
      <h1>Sample Weekly</h1>
      <input aria-label="Search" />
      {isThere && cards.includes('continue') && <Link to={`${ISSUE}?page=${page}`}>{`Continue, page ${page}`}</Link>}
      {isThere && cards.includes('cover') && <button onClick={() => navigate(ISSUE)}>Preview Spring</button>}
      {isThere && cards.includes('name') && <Link to={ISSUE}>Spring</Link>}
    </>
  )
}

function Reader() {
  const navigate = useNavigate()

  return <button autoFocus onClick={() => navigate(-1)}>Back</button>
}

function App() {
  useFocusBehindReader()

  return (
    <main>
      <Routes>
        <Route path="/reading" element={<Titles />} />
        <Route path="/reading/issues/:issueId" element={<Reader />} />
      </Routes>
    </main>
  )
}

async function openAndClose(name: string) {
  const user = userEvent.setup()
  render(<BrowserRouter><App /></BrowserRouter>)
  act(() => screen.getByText(name).focus())
  await user.keyboard('{Enter}')
  const back = await screen.findByRole('button', { name: 'Back' })
  expect(back).toHaveFocus()

  return { user, close: () => user.click(back) }
}

beforeEach(() => {
  cards = ['continue', 'cover', 'name']
  page = 8
  isListThere = true
  window.history.replaceState(null, '', '/reading')
})
afterEach(cleanup)

describe('the focus behind a closed reader', () => {
  it.each(['Preview Spring', 'Spring'])('is on the control that opened it: %s', async (name) => {
    const { close } = await openAndClose(name)
    await close()

    await waitFor(() => expect(screen.getByText(name)).toHaveFocus())
  })

  it('is on the same button when that names another page by now', async () => {
    const { close } = await openAndClose('Continue, page 8')
    page = 12
    await close()

    // Its address has changed along with its name.
    await waitFor(() => expect(screen.getByText('Continue, page 12')).toHaveFocus())
  })

  it('comes back also from the main area, to which the link past the navigation leads', async () => {
    await openAndClose('Spring')
    act(() => {
      screen.getByRole('main').tabIndex = -1
      screen.getByRole('main').focus()
    })
    act(() => window.history.back())

    await waitFor(() => expect(screen.getByRole('link', { name: 'Spring' })).toHaveFocus())
  })

  it('waits on the heading for a list that is still read', async () => {
    const { close } = await openAndClose('Spring')
    isListThere = false
    await close()
    const heading = await screen.findByRole('heading', { name: 'Sample Weekly' })
    expect(heading).toHaveFocus()

    act(showList)
    await waitFor(() => expect(screen.getByRole('link', { name: 'Spring' })).toHaveFocus())
  })

  it('stays on the heading when the card is gone, and where somebody goes meanwhile', async () => {
    const { user, close } = await openAndClose('Spring')
    cards = []
    isListThere = false
    await close()
    expect(await screen.findByRole('heading', { name: 'Sample Weekly' })).toHaveFocus()

    cards = ['name']
    await user.click(screen.getByRole('textbox', { name: 'Search' }))
    // The change of the page is heard of a moment later.
    await act(async () => showList())
    expect(screen.getByRole('link', { name: 'Spring' })).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: 'Search' })).toHaveFocus()
  })
})
