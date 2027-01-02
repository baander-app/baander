import { useState } from 'react'
import { act, cleanup, render, screen } from '@testing-library/react'
import { createMemoryRouter, Outlet, RouterProvider, useParams } from 'react-router-dom'
import { afterEach, describe, expect, it } from 'vitest'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { RouteTitle } from '../RouteTitle'

const NAMES: Partial<Record<string, string>> = { lighthouse: 'Fyrmesteren', copy: 'Fyrmesteren', harbour: 'Havnen' }
let isSlow = false

function Book() {
  const { bookId = '' } = useParams()
  const [isThere, setIsThere] = useState(!isSlow)
  useDocumentTitle(isThere ? NAMES[bookId] : undefined)

  return <button onClick={() => setIsThere(true)}>Arrive</button>
}

function openAt(address: string) {
  const router = createMemoryRouter([{
    element: <><RouteTitle /><Outlet /></>,
    children: [
      { path: '/reading', handle: { title: 'Reading' }, element: <p>Reading</p> },
      { path: '/books', handle: { title: 'Books' }, element: <p>Books</p> },
      { path: '/books/:bookId', handle: { title: 'Book' }, element: <Book /> },
    ],
  }], { initialEntries: [address] })
  render(<RouterProvider router={router} />)

  return (to: string) => act(() => router.navigate(to))
}

afterEach(() => {
  cleanup()
  isSlow = false
})

describe('the title of the document', () => {
  it('names the page, or the item that it shows, and the product last', async () => {
    const goTo = openAt('/reading')
    expect(document.title).toBe('Reading · Bånder')
    await goTo('/books/lighthouse')
    expect(document.title).toBe('Fyrmesteren · Bånder')
    await goTo('/books/harbour')
    expect(document.title).toBe('Havnen · Bånder')
    await goTo('/books')
    expect(document.title).toBe('Books · Bånder')
  })

  it('names the kind of an item until its name is known, and for one that nobody finds', async () => {
    isSlow = true
    const goTo = openAt('/books/lighthouse')
    expect(document.title).toBe('Book · Bånder')
    act(() => screen.getByRole('button').click())
    expect(document.title).toBe('Fyrmesteren · Bånder')

    await goTo('/books/nobody')
    expect(document.title).toBe('Book · Bånder')
  })

  it('keeps the name on the way to another item of the same name', async () => {
    const goTo = openAt('/books/lighthouse')
    await goTo('/books/copy')
    expect(document.title).toBe('Fyrmesteren · Bånder')
  })
})
