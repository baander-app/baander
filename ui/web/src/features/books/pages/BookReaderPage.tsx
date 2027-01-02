import { useCallback, useEffect, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { useParams } from 'react-router-dom'
import { toast } from 'sonner'
import styled from 'styled-components'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { PrintedCover } from '@/features/reader/components/PrintedCover'
import { ReaderNotice } from '@/features/reader/components/ReaderNotice'
import { ReaderRoom, type RoomOfReader } from '@/features/reader/components/ReaderRoom'
import { useOpenedAddress } from '@/features/reader/hooks/use-opened-address'
import { isGone } from '@/shared/api-client/answers'
import { Button } from '@/shared/components/ui/button'
import { Spinner } from '@/shared/components/ui/spinner'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { forgetPlaces } from '../api/book-cache'
import { useDownloadBook } from '../api/hooks'
import type { BookDetail, BookPlace, BookState } from '../api/types'
import { BookReader } from '../components/reader/BookReader'
import { bookRoute, BOOKS_ROUTE, readBookRoute } from '../lib/book-routes'
import { bookProblem, wayOut } from '../lib/book-state'
import { isRefused, refusedState } from '../lib/refusals'
import { useBookFiles, useOpenedBook } from '../services/opened-book'

const Opening = styled.div`
  display: grid;
  height: 100%;
  align-content: center;
  justify-items: center;
  gap: var(--space-md);
  padding: var(--space-lg);
  text-align: center;
`

const Cover = styled(PrintedCover)`
  width: min(14rem, 60%);
  border-radius: var(--radius-lg);
`

const Progress = styled.p`
  ${textRole('body')}
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  margin: 0;
  color: var(--color-muted-foreground);
`

interface Asked {
  place: BookPlace
  /** Whether the list of the finds opens beside the pages. */
  listsFinds: boolean
}

function askedPlace(params: URLSearchParams): Asked | null {
  const section = Number(params.get('section'))
  const character = Number(params.get('character'))
  if (!Number.isSafeInteger(section) || section < 1 || !Number.isSafeInteger(character) || character < 0) return null

  return { place: { section, character }, listsFinds: params.get('list') === 'finds' }
}

interface UnreadableBookProps {
  book: BookDetail
  state: BookState
  onLeave: () => void
}

function UnreadableBook({ book, state, onLeave }: UnreadableBookProps) {
  const download = useDownloadBook()
  const isAdmin = useIsAdmin()
  const advice = wayOut(state, isAdmin)
  const problem = bookProblem(state) ?? 'This book cannot be opened.'

  return (
    <ReaderNotice name={book.title} reason={advice === '' ? problem : `${problem}. ${advice}`}>
      {book.canDownload && (
        <Button variant="secondary" disabled={download.isPending} onClick={() => download.mutate(book)}>
          {download.isPending ? 'Downloading…' : 'Download the file'}
        </Button>
      )}
      <Button variant="ghost" onClick={onLeave}>Back</Button>
    </ReaderNotice>
  )
}

function OpenedBook({ bookId, ...room }: RoomOfReader & { bookId: string }) {
  const client = useQueryClient()
  const opened = useOpenedBook(bookId)
  const { data: book } = opened
  useDocumentTitle(book?.title)
  const isReadable = book?.state === 'readable' && book.sections.length > 0
  const files = useBookFiles(bookId, isReadable)
  const { asked, forgetPlace, searched, search, openInPlace, ...address } = useOpenedAddress(['section', 'character', 'list'], askedPlace)
  const leave = () => address.leave(book ? bookRoute(bookId) : BOOKS_ROUTE)
  const isOutdated = files.data !== undefined && book !== undefined && files.data.revision !== book.revision
  const { refetch: readAgain } = opened
  const { refetch: askForFiles } = files

  /** The text that the reader opened with. The place in the address counts its characters. */
  const [firstText, setFirstText] = useState<string | null>(null)
  if (firstText === null && files.data && !isOutdated) setFirstText(files.data.revision)
  const wasOpen = firstText !== null
  const loadAgain = useCallback(() => {
    if (wasOpen) toast('The text of this book has changed. It was loaded again.', { id: 'book-changed' })
    Promise.all([readAgain(), askForFiles(), forgetPlaces(client, bookId)]).catch(() => undefined)
  }, [wasOpen, readAgain, askForFiles, client, bookId])

  // The text has changed between the two answers, and with it every place.
  useEffect(() => { if (isOutdated) loadAgain() }, [isOutdated, loadAgain])

  if (opened.error && (!book || isOutdated)) {
    const gone = isGone(opened.error)

    return (
      <ReaderNotice reason={gone ? 'This book is not in your libraries.' : 'The book could not be loaded.'}>
        {!gone && <Button variant="secondary" disabled={opened.isFetching} onClick={() => readAgain()}>Retry</Button>}
        <Button variant="ghost" onClick={leave}>Back</Button>
      </ReaderNotice>
    )
  }
  if (book && !isReadable) return <UnreadableBook book={book} state={book.state} onLeave={leave} />
  if (book && isRefused(files.error)) {
    return <UnreadableBook book={book} state={refusedState(files.error) ?? book.state} onLeave={leave} />
  }
  if (book && files.error && (!files.data || isOutdated)) {
    return (
      <ReaderNotice name={book.title} reason="The book could not be prepared for reading.">
        <Button variant="secondary" disabled={files.isFetching} onClick={() => files.refetch()}>Retry</Button>
        <Button variant="ghost" onClick={leave}>Back</Button>
      </ReaderNotice>
    )
  }
  if (!book || !files.data || isOutdated) {
    return (
      <Opening>
        <Cover source={book?.coverUrl ?? null} />
        {book && <ContentText text={book.title} language={book.language} textRole="title" element="h1" />}
        <Progress role="status"><Spinner size={16} />Opening the book…</Progress>
        <Button variant="ghost" onClick={leave}>Back</Button>
      </Opening>
    )
  }

  return (
    <BookReader
      key={book.revision}
      book={book}
      files={files.data.url}
      askForFiles={() => askForFiles({ throwOnError: true })}
      onChanged={loadAgain}
      asked={book.revision === firstText ? asked?.place ?? null : null}
      listsFinds={asked?.listsFinds ?? false}
      searched={searched}
      onSearch={search}
      onTurn={forgetPlace}
      onLeave={leave}
      onOpenBook={nextId => openInPlace(readBookRoute(nextId))}
      onLeaveForBooks={() => openInPlace(BOOKS_ROUTE)}
      {...room}
    />
  )
}

/** Opens each book afresh, so that one never shows the place of another. */
export function BookReaderPage() {
  const { bookId = '' } = useParams<{ bookId: string }>()

  return (
    <ReaderRoom>
      {room => <OpenedBook key={bookId} bookId={bookId} {...room} />}
    </ReaderRoom>
  )
}
