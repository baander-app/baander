import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { FakeServer, Refusal } from '@/features/books/__tests__/fake-server'
import { aBook, pageOf, renderAt } from '@/features/books/__tests__/fixtures'
import type { BookReview } from '@/features/books/api/types'
import { BookReviewTable } from '../BookReviewTable'

const REVIEW = '/api/admin/books/review'
let server: FakeServer

const FIRST = aBook('first')
const SECOND = aBook('second', { title: 'Fyrmesteren, 2. udgave' })
const TALE = aBook('tale', { title: 'Folkeeventyr', authors: [] })
const file = (name: string) => ({ publicId: `${name}-file`, path: `${name}.epub` })
const SAME: BookReview = { book: FIRST, file: file('first'), reason: 'same_edition', other: SECOND }
const NO_AUTHOR: BookReview = { book: TALE, file: file('tale'), reason: 'no_author', other: null }

function mount() {
  renderAt('/', [{ path: '/', element: <BookReviewTable /> }])
  return userEvent.setup()
}

const correct = async (user: ReturnType<typeof userEvent.setup>, path: string, label: string) => {
  await user.click(await screen.findByRole('button', { name: `Correct ${path}` }))
  await user.click(await screen.findByRole('menuitem', { name: label }))
}

beforeEach(() => {
  server = new FakeServer()
  server.on('GET', '/api/books', pageOf([FIRST, SECOND]))
  server.on('GET', REVIEW, pageOf([SAME, NO_AUTHOR]))
  server.on('PATCH', /^\/api\/admin\/books\//, { data: FIRST })
  server.on('POST', /^\/api\/admin\/books\//, { data: FIRST })
})

afterEach(() => {
  cleanup()
  server.close()
})

describe('the review of books', () => {
  it('gives the reason of each file, and the other book of the same edition', async () => {
    mount()
    const table = await screen.findByRole('table', { name: 'Book reviews' })
    const [, first, second] = within(table).getAllByRole('row')

    expect(within(first).getAllByRole('cell').map(cell => cell.textContent)).toEqual([
      'Fyrmesterenfirst.epub',
      'Names the same edition as another book, with other textFyrmesteren, 2. udgave',
      'Correct',
    ])
    expect(second).toHaveTextContent('Nothing names the author')
  })

  it('offers the book of the same edition first when both are joined', async () => {
    const user = mount()
    await correct(user, 'first.epub', 'Join both books')
    expect(await screen.findByRole('radio', { name: /2\. udgave/ })).toBeChecked()
    await user.click(screen.getByRole('button', { name: 'Next' }))
    await user.click(screen.getByRole('button', { name: 'Join books' }))

    await waitFor(() => expect(server.requests('POST', '/api/admin/books/first/join')).toMatchObject([{ body: { book: 'second' } }]))
  })

  it('keeps both books by confirming the title', async () => {
    const user = mount()
    await correct(user, 'first.epub', 'Keep both books')
    await user.click(screen.getByRole('button', { name: 'Keep both' }))

    await waitFor(() => expect(server.requests('PATCH', '/api/admin/books/first')).toMatchObject([{ body: { title: 'Fyrmesteren' } }]))
  })

  it('leaves a tale without an author', async () => {
    const user = mount()
    await correct(user, 'tale.epub', 'Leave without an author')
    await user.click(screen.getByRole('button', { name: 'Leave without an author' }))

    await waitFor(() => expect(server.requests('PATCH', '/api/admin/books/tale')).toMatchObject([{ body: { authors: [] } }]))
  })

  it('says that the list could not be read, and asks again', async () => {
    server.on('GET', REVIEW, new Refusal(500, 'Internal error'))
    const user = mount()
    const retry = await screen.findByRole('button', { name: 'Retry book reviews' }, { timeout: 4000 })
    server.on('GET', REVIEW, pageOf([]))
    await user.click(retry)

    expect(await screen.findByText('No book needs review.')).toBeInTheDocument()
  })
})
